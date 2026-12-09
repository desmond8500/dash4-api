<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ClientLogoRequest;
use App\Http\Resources\BadgeResource;
use App\Models\Badge;
use App\Models\BadgeHolder;
use App\Models\BadgeTemplate;
use App\Models\Project;
use App\Support\BadgePhoto;
use App\Support\QuotePdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Badges (`badges.*`) : liste filtrée (modèle, personne, projet, client, état), numéro et validité, changements
 * d'état en lot avec historique, remplacement d'un badge perdu, PDF (cartes CR80, planche A4, liste de remise).
 * Les routes d'un projet (`projects/{id}/badges`) restent : elles créent la personne avec son badge.
 */
class BadgeController extends Controller
{
    private const RELATIONS = ['holder.client', 'template', 'project', 'client'];

    /**
     * GET /api/v1/badges — `template_id`, `holder_id`, `project_id`, `client_id`, `search`, `status` : un état, `active`,
     * `all`, ou `to_collect` (badge imprimé ou remis d'une personne partie : à récupérer).
     */
    public function list(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.view');
        $status = $request->input('status');
        $page = $this->visible($request)->with(self::RELATIONS)
            ->when($request->filled('template_id'), fn ($q) => $q->where('badge_template_id', $request->integer('template_id')))
            ->when($request->filled('holder_id'), fn ($q) => $q->where('badge_holder_id', $request->integer('holder_id')))
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->integer('project_id')))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($status === 'active', fn ($q) => $q->whereIn('status', Badge::ACTIVE))
            ->when($status === 'to_collect', fn ($q) => $q->toCollect())
            ->when($status && ! in_array($status, ['active', 'all', 'to_collect'], true), fn ($q) => $q->where('status', $status))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhereHas('holder', fn ($h) => $h->search((string) $request->string('search'))));
            })
            ->orderBy(BadgeHolder::query()->select('lastname')->whereColumn('badge_holders.id', 'badges.badge_holder_id'))
            ->orderBy('id')
            ->paginate(min(500, max(1, $request->integer('per_page', 100))));

        return response()->json([
            'data' => BadgeResource::collection($page->items())->resolve($request),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'counts' => $request->filled('template_id') ? $this->visible($request)->where('badge_template_id', $request->integer('template_id'))
                    ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')
                    ->put('to_collect', $this->visible($request)->where('badge_template_id', $request->integer('template_id'))->toCollect()->count()) : null],
        ]);
    }

    public function show(Request $request, Badge $badge): BadgeResource
    {
        $this->authorize('view', $badge);

        return new BadgeResource($badge->load([...self::RELATIONS, 'events.creator']));
    }

    /**
     * PATCH /api/v1/badges/{id} — numéro (unique dans le modèle), validité, projet, client, modèle ;
     * les champs de la personne (prénom, nom, fonction…) modifient sa fiche, comme avant.
     */
    public function update(Request $request, Badge $badge): BadgeResource
    {
        $this->authorize('update', $badge);
        $data = $request->validate([
            'number' => ['sometimes', 'nullable', 'string', 'max:60',
                Rule::unique('badges', 'number')->where('badge_template_id', $request->input('badge_template_id', $badge->badge_template_id))->whereNull('deleted_at')->ignore($badge->id)],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'project_id' => ['sometimes', 'nullable', 'integer', Rule::exists('projects', 'id')->whereNull('deleted_at')],
            'client_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'badge_template_id' => ['sometimes', 'nullable', 'integer', Rule::exists('badge_templates', 'id')->whereNull('deleted_at')],
            ...$this->personRules(),
        ], ['number.unique' => 'Ce numéro est déjà pris dans ce modèle.'], ['number' => 'numéro', 'valid_until' => 'date de validité']);
        if (! empty($data['project_id'])) {
            $this->authorize('view', Project::findOrFail($data['project_id']));
        }
        if (isset($data['badge_template_id']) && $data['badge_template_id'] !== $badge->badge_template_id && $badge->isActive()) {
            $this->ensureNoOtherActive($badge->badge_holder_id, $data['badge_template_id'], $badge->id);
        }

        DB::transaction(function () use ($badge, $data) {
            $person = $this->personData($data);
            if ($person && $badge->holder) {
                $badge->holder->update($person);
            }
            $badge->fill(array_intersect_key($data, array_flip(['number', 'valid_until', 'project_id', 'client_id', 'badge_template_id'])));
            // Nouvelle date de validité : nouvelle alerte 30 jours avant
            if ($badge->isDirty('valid_until')) {
                $badge->expiry_notified_at = null;
            }
            $badge->save();
        });

        return new BadgeResource($badge->refresh()->load(self::RELATIONS));
    }

    /** POST /api/v1/badges/status — `ids` (500 au plus), `status`, `note` facultative : changement en lot, historisé. */
    public function status(Request $request): AnonymousResourceCollection
    {
        $this->allow($request, 'badges.update');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'status' => ['required', Rule::in(array_keys(Badge::STATUSES))],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], [], ['ids' => 'badges', 'status' => 'état']);

        $badges = Badge::query()->with(self::RELATIONS)->whereKey($data['ids'])->get();
        abort_if($badges->count() !== count($data['ids']), 404, 'Badge introuvable.');
        foreach ($badges as $badge) {
            $this->authorize('update', $badge);
            if (in_array($data['status'], Badge::ACTIVE, true) && ! $badge->isActive()) {
                $this->ensureNoOtherActive($badge->badge_holder_id, $badge->badge_template_id, $badge->id);
            }
        }
        DB::transaction(fn () => $badges->each->moveTo($data['status'], $request->user()->id, $data['note'] ?? null));

        return BadgeResource::collection($badges);
    }

    /**
     * POST /api/v1/badges/{id}/replace — badge perdu, expiré ou abîmé : l'ancien passe à « perdu » s'il était
     * encore en circulation, un nouveau badge « à imprimer » est créé avec le numéro suivant du modèle.
     */
    public function replace(Request $request, Badge $badge): JsonResponse
    {
        $this->authorize('update', $badge);
        $this->allow($request, 'badges.create');
        $note = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:500']])['note'] ?? null;

        $new = DB::transaction(function () use ($badge, $request, $note) {
            if ($badge->isActive()) {
                $badge->moveTo('lost', $request->user()->id, $note ?? 'Remplacé');
            }
            $template = $badge->template;
            $validUntil = $badge->valid_until?->isFuture() ? $badge->valid_until
                : ($template?->default_validity_months ? now()->addMonths($template->default_validity_months) : $badge->valid_until);
            $new = new Badge([
                'badge_holder_id' => $badge->badge_holder_id, 'badge_template_id' => $badge->badge_template_id,
                'project_id' => $badge->project_id, 'client_id' => $badge->client_id,
                'number' => $template && ! $template->trashed() ? $template->takeNumber() : null, 'valid_until' => $validUntil,
            ]);
            $new->created_by = $request->user()->id;
            $new->save();
            $new->events()->create(['status' => 'to_print', 'note' => "Remplace le badge {$badge->number}", 'created_by' => $request->user()->id]);

            return $new;
        });

        return (new BadgeResource($new->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function destroy(Badge $badge): JsonResponse
    {
        $this->authorize('delete', $badge);
        $badge->delete();

        return response()->json(['message' => 'Badge supprimé.']);
    }

    /** POST /api/v1/badges/{id}/photo — `logo` : photo d'identité de la personne (recadrée en 3:4). */
    public function storePhoto(ClientLogoRequest $request, Badge $badge): BadgeResource
    {
        $this->authorize('update', $badge);
        BadgePhoto::store($badge->holder, $request->file('logo'));

        return new BadgeResource($badge->refresh()->load(self::RELATIONS));
    }

    /**
     * GET /api/v1/badges/pdf — `ids` (séparés par des virgules), `format` : card (une carte par page, recto puis
     * verso), a4 (planches de 10, versos en miroir) ou handover (liste de remise à signer). Ne change pas l'état :
     * l'appli demande ensuite s'il faut passer les badges à « imprimé ».
     */
    public function pdf(Request $request): Response
    {
        $this->allow($request, 'badges.view');
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->input('ids', '')))));
        abort_if(! $ids, 422, 'Choisissez les badges à imprimer.');
        abort_if(count($ids) > 500, 422, 'Pas plus de 500 badges à la fois.');
        $badges = $this->visible($request)->with(self::RELATIONS)->whereKey($ids)->get()
            ->sortBy(fn (Badge $b) => array_search($b->id, $ids, true))->values();
        abort_if($badges->isEmpty(), 404, 'Badges introuvables.');
        $format = in_array($request->input('format'), ['card', 'a4', 'handover'], true) ? $request->input('format') : 'card';
        $pdf = QuotePdf::badges($badges, $format);
        // Projet commun à tous les badges, sinon le modèle commun
        $common = fn (callable $name) => ($names = $badges->map($name)->filter()->unique())->count() === 1 ? $names->first() : null;
        $name = \App\Support\PdfName::report(null, ['card' => 'Badges', 'a4' => 'Badges (planches A4)', 'handover' => 'Liste de remise des badges'][$format],
            $common(fn (Badge $b) => $b->project?->name), $common(fn (Badge $b) => $b->template?->name));

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    // --- Badges d'un projet (onglet Badges de la fiche projet) ---------------------------

    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        $this->allow($request, 'badges.view');
        $this->authorize('view', $project);

        return BadgeResource::collection($project->badges()->with(self::RELATIONS)->get()
            ->sortBy(fn ($b) => mb_strtolower(($b->holder?->lastname ?? '').' '.($b->holder?->firstname ?? '')))->values());
    }

    /** POST — une personne et son badge, ou `badges` : liste importée (500 au plus). Personne retrouvée par matricule. */
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->allow($request, 'badges.create');
        $this->authorize('view', $project);
        $template = ['badge_template_id' => ['nullable', 'integer', Rule::exists('badge_templates', 'id')->whereNull('deleted_at')]];
        $rules = [...$this->personRules(), 'valid_until' => ['nullable', 'date']];
        if ($request->has('badges')) {
            $data = $request->validate(['badges' => ['required', 'array', 'min:1', 'max:500'], ...$template,
                ...collect($rules)->mapWithKeys(fn ($r, $k) => ["badges.*.{$k}" => $r])->all()]);
            DB::transaction(function () use ($project, $data, $request) {
                foreach ($data['badges'] as $row) {
                    $this->createForProject($project, $row, $data['badge_template_id'] ?? null, $request->user()->id);
                }
            });

            return $this->index($request, $project)->response()->setStatusCode(201);
        }
        $data = $request->validate([...$rules, ...$template]);
        $badge = DB::transaction(fn () => $this->createForProject($project, $data, $data['badge_template_id'] ?? null, $request->user()->id));

        return (new BadgeResource($badge->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /** PDF des badges du projet (`ids`, sinon tous) ; `layout` : cards ou sheet. Les badges sont marqués imprimés. */
    public function projectPdf(Request $request, Project $project): Response
    {
        $this->allow($request, 'badges.view');
        $this->authorize('view', $project);
        $ids = array_filter(array_map('intval', explode(',', (string) $request->input('ids', ''))));
        $badges = $project->badges()->with(self::RELATIONS)->when($ids, fn ($q) => $q->whereKey($ids))->get();
        abort_if($badges->isEmpty(), 422, 'Aucun badge à imprimer.');
        $pdf = QuotePdf::badges($badges, $request->input('layout') === 'sheet' ? 'a4' : 'card');
        $userId = $request->user()->id;
        DB::transaction(function () use ($badges, $userId) {
            foreach ($badges as $badge) {
                $badge->status === 'to_print' ? $badge->moveTo('printed', $userId) : $badge->forceFill(['printed_at' => now()])->save();
            }
        });

        $name = \App\Support\PdfName::project($project, $request->input('layout') === 'sheet' ? 'Badges (planches A4)' : 'Badges');

        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    /** @param  array<string, mixed>  $row */
    private function createForProject(Project $project, array $row, ?int $templateId, int $userId): Badge
    {
        $person = $this->personData($row) + ['client_id' => $project->client_id];
        $person['lastname'] = ($person['lastname'] ?? null) ?: (($person['firstname'] ?? null) ?: 'Sans nom');
        $holder = ! empty($person['employee_number'])
            ? BadgeHolder::query()->where('employee_number', $person['employee_number'])->where('client_id', $project->client_id)->first()
            : null;
        if ($holder) {
            $holder->update($person);
        } else {
            $holder = new BadgeHolder($person);
            $holder->created_by = $userId;
            $holder->save();
        }
        $template = $templateId ? BadgeTemplate::find($templateId) : null;
        $badge = new Badge([
            'badge_holder_id' => $holder->id, 'badge_template_id' => $templateId, 'project_id' => $project->id,
            'client_id' => $project->client_id, 'number' => $template?->takeNumber(), 'valid_until' => $row['valid_until'] ?? null,
        ]);
        $badge->created_by = $userId;
        $badge->save();
        $badge->events()->create(['status' => 'to_print', 'created_by' => $userId]);

        return $badge;
    }

    /** Badges que l'utilisateur peut voir : sans projet, ou d'un projet qui lui est visible. */
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        return Badge::query()->when(! $user->can('projects.view'), fn ($q) => $q->where(fn ($w) => $w->whereNull('project_id')
            ->orWhereIn('project_id', Project::query()->visibleTo($user)->select('id'))));
    }

    private function ensureNoOtherActive(?int $holderId, ?int $templateId, int $exceptId): void
    {
        $exists = Badge::query()->where('badge_holder_id', $holderId)->where('badge_template_id', $templateId)
            ->whereIn('status', Badge::ACTIVE)->whereKeyNot($exceptId)->exists();
        abort_if($exists, 422, 'Cette personne a déjà un badge en cours de ce modèle.');
    }

    /** Champs de la personne acceptés sur les routes de badge (compatibilité de l'onglet Badges du projet). */
    private function personRules(): array
    {
        return [
            'firstname' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lastname' => ['sometimes', 'nullable', 'string', 'max:255'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'department' => ['sometimes', 'nullable', 'string', 'max:255'],
            'division' => ['sometimes', 'nullable', 'string', 'max:255'],
            'employee_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function personData(array $data): array
    {
        $person = array_intersect_key($data, array_flip(['firstname', 'lastname', 'job_title', 'department', 'division', 'employee_number']));
        if (array_key_exists('address', $data)) {
            $person['notes'] = $data['address'];
        }
        if (array_key_exists('lastname', $person) && ! $person['lastname']) {
            unset($person['lastname']);
        }

        return $person;
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
