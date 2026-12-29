<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Models\Plan;
use App\Models\PlanMarker;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Plans d'un chantier (image ou PDF, 30 Mo) et marqueurs d'équipements. Les plans DWG sont à
 * convertir en PDF avant l'envoi : l'hébergement n'a pas d'outil de conversion.
 */
class PlanController extends Controller
{
    /** Repères avec ce qu'il faut pour l'icône et le calque. */
    /** Taille maximale d'un projet DashCAD (texte JSON, fond de plan compris) : 40 Mo. */
    private const CAD_MAX = 41943040;

    public const MARKERS = ['markers.equipment:id,installed_system_id,article_id', 'markers.equipment.article:id,plan_icon_id'];

    /**
     * GET /api/v1/plans — tous les plans des chantiers visibles (mobile : liste et consultation hors ligne),
     * avec le projet, le bâtiment et le niveau. `search` : nom du plan ou du projet.
     */
    public function all(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user->canAny(['sites.view', 'sites.view.own']), 403, "Vous n'avez pas le droit de voir les plans.");
        $search = trim((string) $request->query('search', ''));

        $plans = \App\Models\Plan::query()
            ->whereHas('project', fn ($p) => $p->whereNull('deleted_at')->siteVisibleTo($user))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhereHas('project', fn ($p) => $p->where('name', 'like', "%{$search}%"))))
            ->with([...self::MARKERS, 'project:id,name', 'building:id,name', 'level:id,name'])
            ->orderBy('project_id')->orderBy('position')->orderBy('id')
            ->limit(500)
            ->get();

        return PlanResource::collection($plans);
    }

    public function index(Project $project): AnonymousResourceCollection
    {
        $this->authorize('viewSite', $project);

        return PlanResource::collection($project->plans()->with(self::MARKERS)->get());
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        abort_unless($request->user()->can('sites.create'), 403, "Vous n'avez pas le droit de faire cette action.");
        $this->authorize('manageSite', $project);
        $file = $request->file('file');
        if ($file && in_array(strtolower($file->getClientOriginalExtension()), ['dwg', 'dxf'], true)) {
            abort(422, 'Les plans DWG ne sont pas lus ici : exportez-les en PDF (ou en image) avant de les envoyer.');
        }
        $data = $request->validate([
            'file' => ['required', 'file', 'max:30720', 'mimes:pdf,png,jpg,jpeg,webp'],
            'name' => ['nullable', 'string', 'max:255'],
            ...$this->placeRules($project),
        ], ['file.mimes' => 'Le plan doit être un PDF ou une image (PNG, JPEG, WebP).', 'file.max' => 'Le plan ne doit pas dépasser 30 Mo.'], ['file' => 'plan']);

        $plan = $project->plans()->make([
            'name' => $data['name'] ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'building_id' => $data['building_id'] ?? null,
            'level_id' => $data['level_id'] ?? null,
            'position' => $project->plans()->max('position') + 1,
        ]);
        $plan->path = $file->store("plans/{$project->id}", Plan::DISK);
        $plan->mime = $file->getMimeType() ?? 'application/octet-stream';
        $plan->kind = $plan->mime === 'application/pdf' ? 'pdf' : 'image';
        $plan->size = $file->getSize();
        $plan->created_by = $request->user()->id;
        $plan->save();
        if ($plan->kind === 'image') {
            \App\Support\PdfImage::warm(Plan::DISK, $plan->path, $plan->mime, \App\Support\PdfImage::PLAN_SIDE, true);
        }

        return (new PlanResource($plan->load(self::MARKERS)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Plan $plan): PlanResource
    {
        $this->authorize('update', $plan);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'settings' => ['sometimes', 'array'],
            'settings.hidden_layers' => ['sometimes', 'array', 'max:200'],
            'settings.hidden_layers.*' => ['string', 'max:20'],
            'settings.legend' => ['sometimes', 'boolean'],
            'settings.labels' => ['sometimes', 'boolean'],
            'settings.legend_position' => ['sometimes', Rule::in(['below', 'right', 'overlay'])],
            'settings.legend_x' => ['sometimes', 'numeric', 'between:0,1'],
            'settings.legend_y' => ['sometimes', 'numeric', 'between:0,1'],
            'settings.legend_scale' => ['sometimes', 'numeric', 'between:0.5,2.5'],
            ...$this->placeRules($plan->project),
        ]);
        if (isset($data['settings'])) {
            $data['settings'] = array_merge($plan->settings ?? [], $data['settings']);
        }
        $plan->update($data);

        return new PlanResource($plan->load(self::MARKERS));
    }

    public function destroy(Plan $plan): JsonResponse
    {
        $this->authorize('delete', $plan);
        $plan->delete();

        return response()->json(['message' => 'Plan supprimé.']);
    }

    public function file(Plan $plan): StreamedResponse
    {
        $this->authorize('view', $plan);
        abort_unless(Storage::disk(Plan::DISK)->exists($plan->path), 404, 'Fichier introuvable.');
        $ext = match ($plan->kind) { 'pdf' => 'pdf', Plan::KIND_CAD => 'dashcad', default => pathinfo($plan->path, PATHINFO_EXTENSION) };

        return Storage::disk(Plan::DISK)->response($plan->path, "{$plan->name}.{$ext}", ['Content-Type' => $plan->mime, 'Cache-Control' => 'private, max-age=3600']);
    }

    /** POST /api/v1/plans/{id}/markers — `x`, `y` (0 à 1), `page`, `equipment_id`, `label`, `color`, `client_uuid`. */
    public function storeMarker(Request $request, Plan $plan): JsonResponse
    {
        $this->authorize('update', $plan);
        $this->ensureLegacy($plan);
        $data = $this->markerData($request, $plan, true);
        if (! empty($data['client_uuid']) && PlanMarker::query()->where('client_uuid', $data['client_uuid'])->exists()) {
            return (new PlanResource($plan->load(self::MARKERS)))->response();
        }
        $plan->markers()->create($data);

        return (new PlanResource($plan->refresh()->load(self::MARKERS)))->response()->setStatusCode(201);
    }

    public function updateMarker(Request $request, PlanMarker $marker): PlanResource
    {
        $plan = $marker->plan;
        $this->authorize('update', $plan);
        $this->ensureLegacy($plan);
        $data = array_diff_key($this->markerData($request, $plan, false), ['client_uuid' => true]);
        if (isset($data['rotation'])) {
            $data['rotation'] = (($data['rotation'] % 360) + 360) % 360;
        }
        $marker->update($data);

        return new PlanResource($plan->refresh()->load(self::MARKERS));
    }

    public function destroyMarker(PlanMarker $marker): PlanResource
    {
        $plan = $marker->plan;
        $this->authorize('update', $plan);
        $this->ensureLegacy($plan);
        $marker->delete();

        return new PlanResource($plan->refresh()->load(self::MARKERS));
    }

    /**
     * POST /api/v1/plans/{id}/render — aperçu d'une page fait par l'éditeur (plan, repères visibles, légende),
     * en PNG ou JPEG : c'est lui qui va dans le DOE et le PDF du plan (un plan PDF ne s'affiche pas tel quel dans un PDF).
     */
    public function storeRender(Request $request, Plan $plan): PlanResource
    {
        $this->authorize('update', $plan);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:15360', 'mimes:png,jpg,jpeg'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'width' => ['sometimes', 'integer', 'min:1', 'max:20000'],
            'height' => ['sometimes', 'integer', 'min:1', 'max:20000'],
        ], ['file.max' => "L'aperçu ne doit pas dépasser 15 Mo."], ['file' => 'aperçu']);
        $path = $request->file('file')->store("plans/{$plan->project_id}/renders", Plan::DISK);
        $this->keepRender($plan, (int) ($data['page'] ?? 1), $path, $data['width'] ?? null, $data['height'] ?? null);

        return new PlanResource($plan->load(self::MARKERS));
    }

    public function render(Plan $plan, int $page): StreamedResponse
    {
        $this->authorize('view', $plan);
        $path = $plan->renderPath($page) ?? abort(404, "Pas encore d'aperçu pour cette page : ouvrez le plan dans l'éditeur.");

        return Storage::disk(Plan::DISK)->response($path, "{$plan->name} — page {$page}.".pathinfo($path, PATHINFO_EXTENSION), ['Cache-Control' => 'private, max-age=300']);
    }

    /** GET /api/v1/plans/{id}/pdf — le plan avec ses repères, la légende et la liste des équipements. */
    public function pdf(Request $request, Plan $plan): Response
    {
        $this->authorize('view', $plan);
        $pdf = \App\Support\QuotePdf::plan($plan);
        $name = \App\Support\PdfName::plan($plan->loadMissing('project'));

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    /** Aperçu enregistré pour une page (DOE, PDF du plan) ; l'ancien fichier est supprimé. */
    private function keepRender(Plan $plan, int $page, string $path, ?int $width, ?int $height): void
    {
        $renders = $plan->renders ?? [];
        $old = $renders[(string) $page]['path'] ?? null;
        $renders[(string) $page] = ['path' => $path, 'width' => $width, 'height' => $height, 'updated_at' => now()->toIso8601String()];
        $plan->forceFill(['renders' => $renders])->saveQuietly();
        // Aperçu préparé pour les PDF (DOE, plan) dès son envoi
        \App\Support\PdfImage::warm(Plan::DISK, $path, 'image/png', \App\Support\PdfImage::PLAN_SIDE, true);
        if ($old && $old !== $path) {
            Storage::disk(Plan::DISK)->delete($old);
            \App\Support\PdfImage::forget(Plan::DISK, $old);
        }
    }

    // --- Plans DashCAD ------------------------------------------------------------------------------

    /** Les repères d'un plan DashCAD viennent de DashCAD : pas de modification à la main. */
    private function ensureLegacy(Plan $plan): void
    {
        abort_if($plan->kind === Plan::KIND_CAD, 422, "Les repères d'un plan DashCAD se posent dans DashCAD.");
    }

    /**
     * POST /api/v1/projects/{id}/plans/cad — nouveau plan DashCAD : `name`, `building_id`, `level_id`, `doc` (projet
     * DashCAD en texte JSON, vide par défaut), `client_uuid`.
     */
    public function storeCad(Request $request, Project $project): JsonResponse
    {
        abort_unless($request->user()->can('sites.create'), 403, "Vous n'avez pas le droit de faire cette action.");
        $this->authorize('manageSite', $project);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'doc' => ['sometimes', 'nullable', 'string', 'max:'.self::CAD_MAX],
            'client_uuid' => ['sometimes', 'nullable', 'uuid'],
            ...$this->placeRules($project),
        ], [], ['name' => 'nom', 'doc' => 'plan']);
        // Renvoi d'une création déjà faite (réponse perdue) : le même plan, même mis à la corbeille depuis
        $known = fn () => empty($data['client_uuid']) ? null : $project->plans()->withTrashed()->where('client_uuid', $data['client_uuid'])->first();
        if ($plan = $known()) {
            return (new PlanResource($plan->load(self::MARKERS)))->response()->setStatusCode(200);
        }
        $doc = $data['doc'] ?? null;
        if ($doc !== null) {
            $this->ensureCadDoc($doc);
        }

        $plan = $project->plans()->make([
            'name' => $data['name'],
            'building_id' => $data['building_id'] ?? null,
            'level_id' => $data['level_id'] ?? null,
            'position' => $project->plans()->max('position') + 1,
        ]);
        $plan->client_uuid = $data['client_uuid'] ?? null;
        $plan->kind = Plan::KIND_CAD;
        $plan->mime = Plan::CAD_MIME;
        $plan->created_by = $request->user()->id;
        $this->writeCad($plan, $doc ?? Plan::emptyCad());
        $plan->revision = 1;
        try {
            $plan->save();
        } catch (UniqueConstraintViolationException $e) {
            // Deux envois en même temps : le premier a créé le plan
            Storage::disk(Plan::DISK)->delete($plan->path);
            $existing = $known() ?? throw $e;

            return (new PlanResource($existing->load(self::MARKERS)))->response()->setStatusCode(200);
        }

        return (new PlanResource($plan->load(self::MARKERS)))->response()->setStatusCode(201);
    }

    /** GET /api/v1/plans/{id}/cad — le projet DashCAD (texte JSON) et sa révision. */
    public function cad(Plan $plan): JsonResponse
    {
        $this->authorize('view', $plan);
        abort_unless($plan->kind === Plan::KIND_CAD, 422, "Ce plan n'est pas un plan DashCAD.");
        $disk = Storage::disk(Plan::DISK);
        $doc = $plan->path && $disk->exists($plan->path) ? $disk->get($plan->path) : Plan::emptyCad();

        return response()->json(['data' => ['id' => $plan->id, 'name' => $plan->name, 'revision' => (int) $plan->revision, 'doc' => $doc]]);
    }

    /**
     * PUT /api/v1/plans/{id}/cad — enregistre le projet DashCAD : `doc`, `base_revision` (révision ouverte),
     * `name`, `render` (aperçu en data URL JPEG ou PNG, pour le DOE), `render_width`, `render_height`,
     * `markers` (symboles liés à un équipement : `equipment_id`, `label`, `x`, `y` de 0 à 1) et `on_conflict` :
     *  - `fail` (défaut) : plan modifié ailleurs depuis l'ouverture → 409 avec la révision actuelle ;
     *  - `copy` : l'enregistrement devient un nouveau plan « … (copie du …) », rien n'est perdu (mobile hors ligne) ;
     *  - `overwrite` : remplace la version du serveur.
     */
    public function saveCad(Request $request, Plan $plan): JsonResponse
    {
        $this->authorize('update', $plan);
        abort_unless($plan->kind === Plan::KIND_CAD, 422, "Ce plan n'est pas un plan DashCAD.");
        $data = $request->validate([
            'doc' => ['required', 'string', 'max:'.self::CAD_MAX],
            'base_revision' => ['required', 'integer', 'min:0'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'render' => ['sometimes', 'nullable', 'string', 'max:'.(20 * 1024 * 1024), 'regex:/^data:image\/(png|jpeg);base64,/'],
            'render_width' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20000'],
            'render_height' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20000'],
            'markers' => ['sometimes', 'array', 'max:2000'],
            'markers.*.equipment_id' => ['required', 'integer'],
            'markers.*.label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'markers.*.x' => ['required', 'numeric', 'between:0,1'],
            'markers.*.y' => ['required', 'numeric', 'between:0,1'],
            'on_conflict' => ['sometimes', Rule::in(['fail', 'copy', 'overwrite'])],
        ], ['render.regex' => "L'aperçu doit être une image JPEG ou PNG."], ['doc' => 'plan', 'render' => 'aperçu']);
        $this->ensureCadDoc($data['doc']);

        $conflict = (int) $data['base_revision'] !== (int) $plan->revision;
        $mode = $data['on_conflict'] ?? 'fail';
        if ($conflict && $mode === 'fail') {
            return response()->json([
                'message' => 'Ce plan a été modifié ailleurs depuis son ouverture.',
                'revision' => (int) $plan->revision,
                'updated_at' => $plan->updated_at?->toIso8601String(),
            ], 409);
        }

        $target = $plan;
        if ($conflict && $mode === 'copy') {
            $target = $plan->project->plans()->make([
                'name' => mb_substr(($data['name'] ?? $plan->name).' (copie du '.now()->format('d/m/Y H:i').')', 0, 255),
                'building_id' => $plan->building_id,
                'level_id' => $plan->level_id,
                'position' => $plan->project->plans()->max('position') + 1,
            ]);
            $target->kind = Plan::KIND_CAD;
            $target->mime = Plan::CAD_MIME;
            $target->created_by = $request->user()->id;
            $target->revision = 0;
        } elseif (! empty($data['name'])) {
            $target->name = $data['name'];
        }

        DB::transaction(function () use ($target, $data) {
            $this->writeCad($target, $data['doc']);
            $target->revision = (int) $target->revision + 1;
            $target->save();
            $this->syncCadMarkers($target, $data['markers'] ?? []);
        });
        if (! empty($data['render'])) {
            [$meta, $raw] = explode(',', $data['render'], 2);
            $bytes = base64_decode($raw, true);
            abort_if($bytes === false || $bytes === '', 422, "L'aperçu est illisible.");
            $ext = str_contains($meta, 'png') ? 'png' : 'jpg';
            $path = "plans/{$target->project_id}/renders/".Str::random(40).".{$ext}";
            Storage::disk(Plan::DISK)->put($path, $bytes);
            $this->keepRender($target, 1, $path, $data['render_width'] ?? null, $data['render_height'] ?? null);
        }

        return (new PlanResource($target->refresh()->load(self::MARKERS)))->additional(['meta' => [
            'conflict' => $conflict,
            'copied' => $target->id !== $plan->id,
        ]])->response()->setStatusCode(200);
    }

    /** Projet DashCAD lisible : objet JSON avec une liste `data`. */
    private function ensureCadDoc(string $doc): void
    {
        $decoded = json_decode($doc, true);
        abort_unless(is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']), 422, "Le plan DashCAD est illisible.");
    }

    private function writeCad(Plan $plan, string $doc): void
    {
        $path = $plan->path ?: "plans/{$plan->project_id}/".Str::random(40).'.dashcad';
        Storage::disk(Plan::DISK)->put($path, $doc);
        $plan->path = $path;
        $plan->size = strlen($doc);
    }

    /** Repères du plan = symboles DashCAD liés à un équipement du chantier (les autres sont ignorés). */
    private function syncCadMarkers(Plan $plan, array $markers): void
    {
        $systemIds = $plan->project->installedSystems()->pluck('id');
        $allowed = \App\Models\Equipment::query()->whereIn('installed_system_id', $systemIds)->pluck('id')->flip();
        $keep = [];
        foreach ($markers as $m) {
            $id = (int) $m['equipment_id'];
            if (! $allowed->has($id) || isset($keep[$id])) {
                continue;
            }
            $keep[$id] = true;
            $plan->markers()->updateOrCreate(['equipment_id' => $id, 'page' => 1], [
                'x' => (float) $m['x'], 'y' => (float) $m['y'], 'label' => $m['label'] ?? null, 'show_label' => true,
            ]);
        }
        $plan->markers()->when($keep !== [], fn ($q) => $q->whereNotIn('equipment_id', array_keys($keep)))->delete();
        $plan->markers()->whereNull('equipment_id')->delete();
    }

    private function placeRules(Project $project): array
    {
        return [
            'building_id' => ['sometimes', 'nullable', 'integer', Rule::exists('buildings', 'id')->where('project_id', $project->id)->whereNull('deleted_at')],
            'level_id' => ['sometimes', 'nullable', 'integer', Rule::exists('levels', 'id')->whereIn('building_id', $project->buildings()->pluck('id'))],
        ];
    }

    private function markerData(Request $request, Plan $plan, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $systemIds = $plan->project->installedSystems()->pluck('id');

        return $request->validate([
            'client_uuid' => ['sometimes', 'nullable', 'uuid'],
            'x' => [$required, 'numeric', 'between:0,1'],
            'y' => [$required, 'numeric', 'between:0,1'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'equipment_id' => ['sometimes', 'nullable', 'integer', Rule::exists('equipment', 'id')->whereIn('installed_system_id', $systemIds)->whereNull('deleted_at')],
            'plan_icon_id' => ['sometimes', 'nullable', 'integer', Rule::exists('plan_icons', 'id')->whereNull('deleted_at')],
            'installed_system_id' => ['sometimes', 'nullable', 'integer', Rule::in($systemIds->all())],
            'size' => ['sometimes', 'numeric', 'between:0.005,0.3'],
            'rotation' => ['sometimes', 'integer', 'between:-360,360'],
            'mirrored' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'show_label' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
        ], ['installed_system_id.in' => "Ce système n'est pas sur ce chantier.", 'equipment_id.exists' => "Cet équipement n'est pas sur ce chantier.", 'color.regex' => 'Couleur au format #rrggbb.'], ['x' => 'position', 'y' => 'position']);
    }
}
