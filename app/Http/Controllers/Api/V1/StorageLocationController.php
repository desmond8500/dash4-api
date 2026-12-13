<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StorageLocation;
use App\Support\StorageLocationTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Emplacements du stock, imbriqués (magasin › armoire › étagère › bac) : stock.view pour consulter
 * (avec le nombre d'articles et de pièces rangées, directement et dans les sous-emplacements),
 * stock.create / update / delete pour les gérer.
 * Les articles d'un emplacement : GET /articles?storage_location_id=… (&nested=1 avec ses sous-emplacements).
 */
class StorageLocationController extends Controller
{
    /** GET /storage-locations — dans l'ordre de l'arbre (chaque parent suivi de ses enfants). Filtres : all=1, search, parent_id. */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('stock.view'), 403);
        $locations = $this->counts(StorageLocation::query()->when(! $request->boolean('all'), fn ($q) => $q->where('is_active', true))->get());
        if ($request->filled('search')) {
            $term = mb_strtolower(trim((string) $request->string('search')));
            $locations = $locations->filter(fn (StorageLocation $l) => str_contains(mb_strtolower($l->path()), $term) || mb_strtolower((string) $l->code) === $term);
        }
        if ($request->has('parent_id')) {
            $parent = $request->input('parent_id');
            $locations = $locations->filter(fn (StorageLocation $l) => $parent === null || $parent === '' || $parent === 'root' ? $l->parent_id === null : $l->parent_id === (int) $parent);
        }

        return response()->json(['data' => $this->sorted($locations)->map(fn ($l) => $this->present($l, $request))->values()]);
    }

    /** GET /storage-locations/{id} — avec ses parents (fil d'Ariane) et ses sous-emplacements directs. */
    public function show(Request $request, StorageLocation $location): JsonResponse
    {
        abort_unless($request->user()->can('stock.view'), 403);
        $all = $this->counts(StorageLocation::query()->get());
        $location = $all->firstWhere('id', $location->id) ?? $location;
        $children = $this->sorted($all->where('parent_id', $location->id));

        return response()->json(['data' => [
            ...$this->present($location, $request),
            'ancestors' => StorageLocationTree::ancestors($location->id),
            'children' => $children->map(fn ($c) => $this->present($c, $request))->values(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('stock.create'), 403);
        $location = StorageLocation::create($this->validated($request, null));

        return $this->show($request, $location)->setStatusCode(201);
    }

    public function update(Request $request, StorageLocation $location): JsonResponse
    {
        abort_unless($request->user()->can('stock.update'), 403);
        $location->update($this->validated($request, $location));

        return $this->show($request, $location);
    }

    public function destroy(Request $request, StorageLocation $location): JsonResponse
    {
        abort_unless($request->user()->can('stock.delete'), 403);
        abort_if($location->children()->exists(), 422, "D'autres emplacements sont rangés dedans : déplacez-les ou supprimez-les d'abord.");
        abort_if($location->articles()->exists(), 422, 'Des articles sont rangés ici : changez leur emplacement, ou désactivez celui-ci.');
        $location->delete();

        return response()->json(['message' => 'Emplacement supprimé.']);
    }

    /**
     * Nombre d'articles et de pièces : directement dans l'emplacement, et au total avec ses sous-emplacements.
     *
     * @param  Collection<int, StorageLocation>  $locations
     * @return Collection<int, StorageLocation>
     */
    private function counts(Collection $locations): Collection
    {
        $direct = \App\Models\Article::query()->toBase()->where('is_active', true)->whereNotNull('storage_location_id')
            ->groupBy('storage_location_id')
            ->selectRaw('storage_location_id, count(*) as n, sum(case when quantity > 0 then quantity else 0 end) as units')
            ->get()->keyBy('storage_location_id');
        foreach ($locations as $l) {
            $count = 0;
            $units = 0.0;
            foreach (StorageLocationTree::descendantIds($l->id) as $id) {
                $count += (int) ($direct[$id]->n ?? 0);
                $units += (float) ($direct[$id]->units ?? 0);
            }
            $l->setAttribute('articles_count', (int) ($direct[$l->id]->n ?? 0));
            $l->setAttribute('units', (float) ($direct[$l->id]->units ?? 0));
            $l->setAttribute('total_articles_count', $count);
            $l->setAttribute('total_units', $units);
        }

        return $locations;
    }

    /** Ordre de l'arbre : par chemin (« A », « A › 1 », « A › 2 », « B »…). */
    private function sorted(Collection $locations): Collection
    {
        return $locations->sortBy(fn (StorageLocation $l) => mb_strtolower(str_replace(StorageLocationTree::SEPARATOR, "\u{1}", $l->path())), SORT_NATURAL)->values();
    }

    private function validated(Request $request, ?StorageLocation $location): array
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('storage_locations', 'id')->whereNull('deleted_at')],
            'name' => [$location ? 'sometimes' : 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:50', Rule::unique('storage_locations', 'code')->ignore($location?->id)->whereNull('deleted_at')],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['code.unique' => 'Ce code est déjà utilisé.'], ['name' => 'nom', 'code' => 'code', 'parent_id' => 'emplacement parent']);

        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $location?->parent_id;
        $parentId = $parentId !== null ? (int) $parentId : null;
        $name = trim((string) ($data['name'] ?? $location?->name));

        if ($location && $parentId !== null && in_array($parentId, StorageLocationTree::descendantIds($location->id), true)) {
            throw ValidationException::withMessages(['parent_id' => 'Un emplacement ne peut pas être rangé dans lui-même ni dans un de ses sous-emplacements.']);
        }
        $depth = ($parentId !== null ? StorageLocationTree::depth($parentId) + 1 : 0) + ($location ? StorageLocationTree::height($location->id) : 0);
        if ($depth >= StorageLocationTree::MAX_DEPTH) {
            throw ValidationException::withMessages(['parent_id' => 'Trop de niveaux : '.StorageLocationTree::MAX_DEPTH.' au plus.']);
        }
        $taken = StorageLocation::query()->where('parent_id', $parentId)->where('name', $name)
            ->when($location, fn ($q) => $q->whereKeyNot($location->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => $parentId === null ? 'Cet emplacement existe déjà.' : 'Cet emplacement existe déjà à cet endroit.']);
        }

        return $data;
    }

    private function present(StorageLocation $l, Request $request): array
    {
        return [
            ...$l->only(['id', 'name', 'code', 'description', 'is_active']),
            'parent_id' => $l->parent_id,
            'path' => $l->path(),
            'depth' => StorageLocationTree::depth($l->id),
            'children_count' => StorageLocationTree::nodes()->where('parent_id', $l->id)->count(),
            'articles_count' => (int) ($l->articles_count ?? 0),
            'units' => (float) ($l->units ?? 0),
            'total_articles_count' => (int) ($l->total_articles_count ?? $l->articles_count ?? 0),
            'total_units' => (float) ($l->total_units ?? $l->units ?? 0),
            'can' => ['update' => $request->user()->can('stock.update'), 'delete' => $request->user()->can('stock.delete')],
        ];
    }
}
