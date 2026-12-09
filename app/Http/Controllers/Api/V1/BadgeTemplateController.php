<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ClientLogoRequest;
use App\Http\Resources\BadgeResource;
use App\Http\Resources\BadgeTemplateResource;
use App\Models\Badge;
use App\Models\BadgeHolder;
use App\Models\BadgeTemplate;
use App\Models\Project;
use App\Support\BadgeLayout;
use App\Support\QuotePdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Modèles de badge : liste (`badges.view`), dessin (`badges.templates` : réglages, mise en page libre recto et
 * verso, images, duplication), affectation à des personnes (`badges.create`) et aperçu PDF.
 */
class BadgeTemplateController extends Controller
{
    private const RELATIONS = ['client:id,name', 'project:id,name'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->allow($request, 'badges.view');

        return BadgeTemplateResource::collection(BadgeTemplate::query()->with(self::RELATIONS)
            ->withCount(['activeBadges', 'toPrintBadges'])
            // Modèles d'un client : les siens et ceux qui ne sont à personne
            ->when($request->filled('client_id'), fn ($q) => $q->where(fn ($w) => $w->where('client_id', $request->integer('client_id'))->orWhereNull('client_id')))
            ->when($request->filled('project_id'), fn ($q) => $q->where(fn ($w) => $w->where('project_id', $request->integer('project_id'))->orWhereNull('project_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhereHas('client', fn ($c) => $c->where('name', 'like', $like)));
            })
            ->orderBy('name')->get());
    }

    public function show(Request $request, BadgeTemplate $template): BadgeTemplateResource
    {
        $this->allow($request, 'badges.view');

        return new BadgeTemplateResource($template->load(self::RELATIONS)->loadCount(['activeBadges', 'toPrintBadges']));
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.templates');
        $template = BadgeTemplate::create($this->data($request, true));

        return (new BadgeTemplateResource($template->refresh()->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(Request $request, BadgeTemplate $template): BadgeTemplateResource
    {
        $this->allow($request, 'badges.templates');
        $template->update($this->data($request, false, $template));

        return new BadgeTemplateResource($template->refresh()->load(self::RELATIONS)->loadCount(['activeBadges', 'toPrintBadges']));
    }

    public function destroy(Request $request, BadgeTemplate $template): JsonResponse
    {
        $this->allow($request, 'badges.delete');
        $template->delete();

        return response()->json(['message' => 'Modèle supprimé.']);
    }

    /** POST /api/v1/badge-templates/{id}/duplicate — même dessin et mêmes images, compteur à 1. */
    public function duplicate(Request $request, BadgeTemplate $template): JsonResponse
    {
        $this->allow($request, 'badges.templates');
        $copy = $template->replicate(['next_number']);
        $copy->name = mb_substr($template->name.' (copie)', 0, 255);
        $copy->next_number = 1;
        foreach (['logo_path', 'background_path', 'back_background_path'] as $column) {
            if ($template->{$column} && Storage::disk('public')->exists($template->{$column})) {
                $path = 'badges/templates/'.uniqid('', true).'.'.pathinfo($template->{$column}, PATHINFO_EXTENSION);
                Storage::disk('public')->copy($template->{$column}, $path);
                $copy->{$column} = $path;
            }
        }
        $copy->save();

        return (new BadgeTemplateResource($copy->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /** POST /api/v1/badge-templates/{id}/images/{kind} — kind : logo, background (recto) ou back_background ; fichier `logo`. */
    public function storeImage(ClientLogoRequest $request, BadgeTemplate $template, string $kind): BadgeTemplateResource
    {
        $this->allow($request, 'badges.templates');
        $column = $this->imageColumn($kind);
        $old = $template->{$column};
        $template->forceFill([$column => $request->file('logo')->store('badges/templates', 'public')])->save();
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return new BadgeTemplateResource($template->load(self::RELATIONS));
    }

    public function destroyImage(Request $request, BadgeTemplate $template, string $kind): BadgeTemplateResource
    {
        $this->allow($request, 'badges.templates');
        $column = $this->imageColumn($kind);
        if ($template->{$column}) {
            Storage::disk('public')->delete($template->{$column});
            $template->forceFill([$column => null])->save();
        }

        return new BadgeTemplateResource($template->load(self::RELATIONS));
    }

    /**
     * POST /api/v1/badge-templates/{id}/assign — `holder_ids` (500 au plus), `valid_until`, `project_id`, `client_id`
     * facultatifs. Un badge « à imprimer » par personne, numéroté par le compteur du modèle. Une personne qui a
     * déjà un badge actif de ce modèle, ou qui est partie, est laissée de côté (liste `skipped`).
     */
    public function assign(Request $request, BadgeTemplate $template): JsonResponse
    {
        $this->allow($request, 'badges.create');
        $data = $request->validate([
            'holder_ids' => ['required', 'array', 'min:1', 'max:500'],
            'holder_ids.*' => ['integer', 'distinct', Rule::exists('badge_holders', 'id')->whereNull('deleted_at')],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'project_id' => ['sometimes', 'nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
            'client_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
        ], ['holder_ids.required' => 'Choisissez au moins une personne.'], ['holder_ids' => 'personnes', 'valid_until' => 'date de validité']);

        $project = isset($data['project_id']) ? Project::find($data['project_id']) : null;
        if ($project) {
            $this->authorize('view', $project);
        }
        $clientId = $data['client_id'] ?? $project?->client_id ?? $template->client_id;
        $validUntil = array_key_exists('valid_until', $data)
            ? $data['valid_until']
            : ($template->default_validity_months ? now()->addMonths($template->default_validity_months)->toDateString() : null);

        $holders = BadgeHolder::query()->with('client')->whereKey($data['holder_ids'])->get()->keyBy('id');
        $taken = Badge::query()->where('badge_template_id', $template->id)->whereIn('status', Badge::ACTIVE)
            ->whereIn('badge_holder_id', $data['holder_ids'])->pluck('badge_holder_id')->all();

        $created = [];
        $skipped = [];
        DB::transaction(function () use ($data, $holders, $taken, $template, $project, $clientId, $validUntil, $request, &$created, &$skipped) {
            foreach ($data['holder_ids'] as $id) {
                $holder = $holders[$id];
                if (in_array($id, $taken, true)) {
                    $skipped[] = ['id' => $id, 'name' => $holder->fullName(), 'reason' => 'a déjà un badge en cours de ce modèle'];

                    continue;
                }
                if ($holder->status === 'left') {
                    $skipped[] = ['id' => $id, 'name' => $holder->fullName(), 'reason' => 'est partie'];

                    continue;
                }
                $badge = new Badge([
                    'badge_holder_id' => $id, 'badge_template_id' => $template->id, 'project_id' => $project?->id,
                    'client_id' => $clientId, 'number' => $template->takeNumber(), 'valid_until' => $validUntil,
                ]);
                $badge->created_by = $request->user()->id;
                $badge->save();
                $badge->events()->create(['status' => 'to_print', 'created_by' => $request->user()->id]);
                $created[] = $badge;
            }
        });

        $count = count($created);

        return response()->json([
            'data' => BadgeResource::collection(collect($created)->each->load(['holder.client', 'template', 'project', 'client']))->resolve($request),
            'skipped' => $skipped,
            'message' => $count ? "{$count} badge(s) créé(s)." : 'Aucun badge créé.',
        ], 201);
    }

    /**
     * GET /api/v1/badge-templates/{id}/preview — PDF d'une carte (recto, et verso s'il y en a un) avec une
     * personne de l'annuaire (`holder_id`) ou une personne exemple.
     */
    public function preview(Request $request, BadgeTemplate $template): Response
    {
        $this->allow($request, 'badges.view');
        $holder = $request->filled('holder_id')
            ? BadgeHolder::query()->findOrFail($request->integer('holder_id'))
            : new BadgeHolder(['firstname' => 'Awa', 'lastname' => 'Ndiaye', 'job_title' => 'Responsable sécurité', 'department' => 'Exploitation',
                'division' => 'Direction technique', 'company_name' => $template->client?->name ?? 'Société exemple', 'employee_number' => 'M-0042',
                'phone' => '77 000 00 00', 'blood_group' => 'O+', 'emergency_contact' => 'Moussa Ndiaye — 77 111 11 11', 'extra_1' => 'Autre 1', 'extra_2' => 'Autre 2']);
        $badge = new Badge(['number' => BadgeLayout::formatNumber($template->number_format ?: '{####}', (int) $template->next_number),
            'valid_until' => now()->addMonths($template->default_validity_months ?: 12)->toDateString()]);
        $badge->setRelation('holder', $holder);
        $badge->setRelation('template', $template);
        $badge->setRelation('project', $template->project);
        $badge->setRelation('client', $template->client);

        return QuotePdf::badges(collect([$badge]), 'card')->stream(\App\Support\PdfName::report(null, 'Aperçu de badge', $template->project?->name, $template->name));
    }

    private function data(Request $request, bool $creating, ?BadgeTemplate $template = null): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'client_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'project_id' => ['sometimes', 'nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
            'name' => [$req, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'orientation' => ['sometimes', 'in:landscape,portrait'],
            'has_back' => ['sometimes', 'boolean'],
            'primary_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'text_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fields' => ['sometimes', 'array'],
            'fields.*' => ['string', Rule::in(array_keys(BadgeTemplate::FIELDS))],
            'footer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'number_format' => ['sometimes', 'string', 'max:60'],
            'next_number' => ['sometimes', 'integer', 'min:1', 'max:99999999'],
            'default_validity_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
            ...BadgeLayout::rules('front_layout'),
            ...BadgeLayout::rules('back_layout'),
        ], [
            'primary_color.regex' => 'Couleur au format #rrggbb.',
            'text_color.regex' => 'Couleur au format #rrggbb.',
            'front_layout.max' => 'Une face compte au plus '.BadgeLayout::MAX_ELEMENTS.' éléments.',
            'back_layout.max' => 'Une face compte au plus '.BadgeLayout::MAX_ELEMENTS.' éléments.',
        ], ['name' => 'nom', 'number_format' => 'format du numéro', 'default_validity_months' => 'validité par défaut']);

        foreach (['front_layout', 'back_layout'] as $side) {
            if (array_key_exists($side, $data)) {
                $data[$side] = BadgeLayout::clean($data[$side]);
            }
        }
        if (isset($data['project_id']) && ! array_key_exists('client_id', $data) && ! ($template?->client_id)) {
            $data['client_id'] = Project::query()->whereKey($data['project_id'])->value('client_id');
        }

        return $data;
    }

    private function imageColumn(string $kind): string
    {
        return match ($kind) {
            'logo' => 'logo_path',
            'background' => 'background_path',
            'back_background' => 'back_background_path',
            default => abort(404, 'Image inconnue.'),
        };
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
