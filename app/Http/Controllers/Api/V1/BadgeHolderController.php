<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ClientLogoRequest;
use App\Http\Resources\BadgeHolderResource;
use App\Models\BadgeHolder;
use App\Models\BadgeTemplate;
use App\Support\BadgePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Personnes qui portent un badge (`badges.*`) : annuaire, fiche, photo (recadrée en 3:4), import d'une liste
 * collée depuis un tableur (doublons signalés), photos en lot nommées par matricule.
 */
class BadgeHolderController extends Controller
{
    /**
     * GET /api/v1/badge-holders — `search`, `client_id`, `status` (active par défaut, left, all),
     * `template_id` (personnes qui ont un badge actif de ce modèle), `without_template_id` (celles qui n'en ont pas).
     */
    public function index(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.view');
        $status = $request->input('status', 'active');
        $page = BadgeHolder::query()->with('client:id,name')->withCount('activeBadges')
            ->search($request->input('search'))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('client_id'), fn ($q) => $q->where('client_id', $request->integer('client_id')))
            ->when($request->filled('template_id'), fn ($q) => $q->whereHas('activeBadges', fn ($b) => $b->where('badge_template_id', $request->integer('template_id'))))
            ->when($request->filled('without_template_id'), fn ($q) => $q->whereDoesntHave('activeBadges', fn ($b) => $b->where('badge_template_id', $request->integer('without_template_id'))))
            ->orderBy('lastname')->orderBy('firstname')->orderBy('id')
            ->paginate(min(200, max(1, $request->integer('per_page', 50))));

        return response()->json([
            'data' => BadgeHolderResource::collection($page->items())->resolve($request),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, BadgeHolder $holder): BadgeHolderResource
    {
        $this->allow($request, 'badges.view');

        return new BadgeHolderResource($holder->load(['client:id,name', 'badges' => fn ($q) => $q->latest()->orderByDesc('id'), 'badges.template', 'badges.project', 'badges.client', 'badges.holder']));
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.create');
        $holder = new BadgeHolder($request->validate($this->rules(true), [], $this->attributes()));
        $holder->created_by = $request->user()->id;
        $holder->save();

        return (new BadgeHolderResource($holder->load('client:id,name')))->response()->setStatusCode(201);
    }

    public function update(Request $request, BadgeHolder $holder): BadgeHolderResource
    {
        $this->allow($request, 'badges.update');
        $data = $request->validate($this->rules(false), [], $this->attributes());
        if (($data['status'] ?? null) === 'left' && $holder->status !== 'left') {
            $data['left_at'] ??= now()->toDateString();
        }
        if (($data['status'] ?? null) === 'active') {
            $data['left_at'] = null;
        }
        $holder->update($data);

        return new BadgeHolderResource($holder->load('client:id,name')->loadCount('activeBadges'));
    }

    /** Une personne dont un badge a été imprimé ne se supprime pas : elle passe à « partie ». */
    public function destroy(Request $request, BadgeHolder $holder): JsonResponse
    {
        $this->allow($request, 'badges.delete');
        abort_if($holder->badges()->where(fn ($q) => $q->whereNotNull('printed_at')->orWhereIn('status', ['printed', 'given']))->exists(), 422,
            'Cette personne a des badges imprimés : passez-la à « partie » pour garder son historique.');
        DB::transaction(function () use ($holder) {
            $holder->badges()->delete();
            $holder->delete();
        });

        return response()->json(['message' => 'Personne supprimée.']);
    }

    /** POST /api/v1/badge-holders/{id}/photo — `logo` : photo d'identité, recadrée au format 3:4. */
    public function storePhoto(ClientLogoRequest $request, BadgeHolder $holder): BadgeHolderResource
    {
        $this->allow($request, 'badges.update');
        BadgePhoto::store($holder, $request->file('logo'));

        return new BadgeHolderResource($holder->load('client:id,name'));
    }

    public function destroyPhoto(Request $request, BadgeHolder $holder): BadgeHolderResource
    {
        $this->allow($request, 'badges.update');
        if ($holder->photo_path) {
            Storage::disk('public')->delete($holder->photo_path);
            $holder->forceFill(['photo_path' => null])->save();
        }

        return new BadgeHolderResource($holder->load('client:id,name'));
    }

    /**
     * POST /api/v1/badge-holders/import — `rows` (1 000 au plus, mêmes champs que la fiche), `client_id` commun
     * facultatif, `on_duplicate` : skip (par défaut) ou update. Doublon = même matricule dans la même société,
     * ou même prénom et nom dans la même société. `template_id` (+ `valid_until`, `project_id`) : affecte aussitôt.
     */
    public function import(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.create');
        $rules = collect($this->rules(true))->except(['status', 'left_at'])->mapWithKeys(fn ($r, $k) => ["rows.*.{$k}" => $r])->all();
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            ...$rules,
            'client_id' => ['sometimes', 'nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'on_duplicate' => ['sometimes', 'in:skip,update'],
            'template_id' => ['sometimes', 'nullable', 'integer', Rule::exists('badge_templates', 'id')->whereNull('deleted_at')],
        ], ['rows.*.lastname.required' => 'Ligne :position : le nom est obligatoire.'], ['rows' => 'lignes']);

        $update = ($data['on_duplicate'] ?? 'skip') === 'update';
        $created = [];
        $updated = [];
        $skipped = [];
        DB::transaction(function () use ($data, $update, $request, &$created, &$updated, &$skipped) {
            foreach ($data['rows'] as $i => $row) {
                $row['client_id'] ??= $data['client_id'] ?? null;
                $row = array_filter($row, fn ($v) => $v !== null && $v !== '');
                $existing = $this->duplicateOf($row);
                if ($existing && ! $update) {
                    $skipped[] = ['row' => $i + 1, 'name' => trim(($row['firstname'] ?? '').' '.$row['lastname']), 'existing_id' => $existing->id];

                    continue;
                }
                if ($existing) {
                    $existing->update($row);
                    $updated[] = $existing->id;

                    continue;
                }
                $holder = new BadgeHolder($row);
                $holder->created_by = $request->user()->id;
                $holder->save();
                $created[] = $holder->id;
            }
        });

        $assigned = 0;
        if (! empty($data['template_id']) && ($ids = [...$created, ...$updated])) {
            $request->merge(['holder_ids' => $ids]);
            $response = app(BadgeTemplateController::class)->assign($request, BadgeTemplate::findOrFail($data['template_id']));
            $assigned = count($response->getData(true)['data'] ?? []);
        }

        return response()->json([
            'data' => ['created' => count($created), 'updated' => count($updated), 'skipped' => $skipped, 'assigned' => $assigned, 'ids' => [...$created, ...$updated]],
            'message' => count($created).' personne(s) ajoutée(s)'.($updated ? ', '.count($updated).' mise(s) à jour' : '').($skipped ? ', '.count($skipped).' doublon(s) laissé(s) de côté' : '').'.',
        ], 201);
    }

    /**
     * POST /api/v1/badge-holders/photos — `files[]` (200 au plus) nommés par matricule (`M-0042.jpg`) ou par
     * « Prénom Nom » : chaque photo va à la personne trouvée, recadrée en 3:4.
     */
    public function photos(Request $request): JsonResponse
    {
        $this->allow($request, 'badges.update');
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:200'],
            'files.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], [], ['files' => 'photos', 'files.*' => 'photo']);

        $matched = [];
        $unmatched = [];
        foreach ($request->file('files') as $file) {
            $stem = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
            $holder = BadgeHolder::query()->whereRaw('LOWER(employee_number) = ?', [mb_strtolower($stem)])->first()
                ?? BadgeHolder::query()->get(['id', 'firstname', 'lastname', 'photo_path'])
                    ->first(fn ($h) => in_array(mb_strtolower($stem), [mb_strtolower($h->fullName()), mb_strtolower(trim($h->lastname.' '.$h->firstname))], true));
            if (! $holder) {
                $unmatched[] = $file->getClientOriginalName();

                continue;
            }
            BadgePhoto::store($holder, $file);
            $matched[] = ['file' => $file->getClientOriginalName(), 'holder_id' => $holder->id, 'name' => $holder->fullName()];
        }

        return response()->json([
            'data' => ['matched' => $matched, 'unmatched' => $unmatched],
            'message' => count($matched).' photo(s) rattachée(s)'.($unmatched ? ', '.count($unmatched).' sans personne' : '').'.',
        ]);
    }

    /**
     * POST /api/v1/badge-holders/{id}/merge — `from_id` : le doublon, fondu dans cette fiche puis supprimé.
     * Ses badges passent sur cette fiche ; les champs vides d'ici prennent ses valeurs ; sa photo n'est reprise
     * que si cette fiche n'en a pas. Refusé si les deux ont un badge en cours du même modèle.
     */
    public function merge(Request $request, BadgeHolder $holder): BadgeHolderResource
    {
        $this->allow($request, 'badges.update');
        $data = $request->validate([
            'from_id' => ['required', 'integer', Rule::notIn([$holder->id]), Rule::exists('badge_holders', 'id')->whereNull('deleted_at')],
        ], ['from_id.not_in' => 'Choisissez une autre personne que celle-ci.'], ['from_id' => 'doublon']);
        $from = BadgeHolder::query()->findOrFail($data['from_id']);

        $clash = BadgeTemplate::query()
            ->whereIn('id', $holder->activeBadges()->select('badge_template_id'))
            ->whereIn('id', $from->activeBadges()->select('badge_template_id'))
            ->pluck('name');
        abort_if($clash->isNotEmpty(), 422, 'Les deux personnes ont un badge en cours du modèle « '.$clash->implode(' », « ')
            .' » : remplacez ou supprimez l\'un des deux avant de fusionner.');

        DB::transaction(function () use ($holder, $from, $request) {
            $fill = [];
            foreach (BadgeHolder::EDITABLE as $field) {
                if (in_array($field, ['status', 'left_at', 'notes'], true)) {
                    continue;
                }
                if (blank($holder->{$field}) && filled($from->{$field})) {
                    $fill[$field] = $from->{$field};
                }
            }
            if (filled($from->notes)) {
                $fill['notes'] = trim(($holder->notes ? $holder->notes."\n" : '').$from->notes);
            }
            if (! $holder->photo_path && $from->photo_path) {
                $fill['photo_path'] = $from->photo_path;
            } elseif ($from->photo_path) {
                Storage::disk('public')->delete($from->photo_path);
            }
            $holder->forceFill($fill)->save();
            foreach ($from->badges()->get() as $badge) {
                $badge->forceFill(['badge_holder_id' => $holder->id])->save();
                $badge->events()->create(['status' => $badge->status, 'note' => 'Fiche fusionnée avec celle de '.$holder->fullName(), 'created_by' => $request->user()->id]);
            }
            $from->forceFill(['photo_path' => null])->save();
            $from->delete();
        });

        return new BadgeHolderResource($holder->refresh()->load('client:id,name')->loadCount('activeBadges'));
    }

    /** @param  array<string, mixed>  $row */
    private function duplicateOf(array $row): ?BadgeHolder
    {
        $company = fn ($q) => isset($row['client_id']) ? $q->where('client_id', $row['client_id'])
            : (isset($row['company_name']) ? $q->where('company_name', $row['company_name']) : $q->whereNull('client_id'));
        if (! empty($row['employee_number'])) {
            $found = BadgeHolder::query()->where('employee_number', $row['employee_number'])->where($company)->first();
            if ($found) {
                return $found;
            }
        }

        return BadgeHolder::query()->whereRaw('LOWER(lastname) = ?', [mb_strtolower($row['lastname'])])
            ->whereRaw('LOWER(COALESCE(firstname, \'\')) = ?', [mb_strtolower($row['firstname'] ?? '')])
            ->where($company)->first();
    }

    private function rules(bool $creating): array
    {
        $s = $creating ? [] : ['sometimes'];

        return [
            'firstname' => [...$s, 'nullable', 'string', 'max:255'],
            'lastname' => [...($creating ? ['required'] : ['sometimes', 'required']), 'string', 'max:255'],
            'job_title' => [...$s, 'nullable', 'string', 'max:255'],
            'department' => [...$s, 'nullable', 'string', 'max:255'],
            'division' => [...$s, 'nullable', 'string', 'max:255'],
            'client_id' => [...$s, 'nullable', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'company_name' => [...$s, 'nullable', 'string', 'max:255'],
            'employee_number' => [...$s, 'nullable', 'string', 'max:100'],
            'phone' => [...$s, 'nullable', 'string', 'max:50'],
            'email' => [...$s, 'nullable', 'email:filter', 'max:255'],
            'blood_group' => [...$s, 'nullable', 'string', 'max:10'],
            'emergency_contact' => [...$s, 'nullable', 'string', 'max:255'],
            'extra_1' => [...$s, 'nullable', 'string', 'max:255'],
            'extra_2' => [...$s, 'nullable', 'string', 'max:255'],
            'status' => [...$s, 'in:active,left'],
            'left_at' => [...$s, 'nullable', 'date'],
            'notes' => [...$s, 'nullable', 'string', 'max:2000'],
        ];
    }

    private function attributes(): array
    {
        return ['firstname' => 'prénom', 'lastname' => 'nom', 'job_title' => 'fonction', 'employee_number' => 'matricule', 'company_name' => 'société', 'blood_group' => 'groupe sanguin'];
    }

    private function allow(Request $request, string $permission): void
    {
        abort_unless($request->user()->can($permission), 403, "Vous n'avez pas le droit de faire cette action.");
    }
}
