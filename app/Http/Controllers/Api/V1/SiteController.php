<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\EquipmentProgress;
use App\Support\LevelNames;
use App\Support\RoomNames;
use App\Http\Resources\SiteResource;
use App\Models\Building;
use App\Models\Level;
use App\Models\Project;
use App\Models\Room;
use App\Models\System;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Chantier d'un projet (`sites.*`) : arbre complet (bâtiments → niveaux → pièces, systèmes installés et
 * équipements) et gestion des bâtiments, niveaux et pièces ; catalogue des systèmes.
 */
class SiteController extends Controller
{
    public const TREE = [
        'buildings.levels.rooms',
        'installedSystems.system',
        'installedSystems.equipment.article:id,designation,reference,image_path,image_padding,plan_icon_id',
        'installedSystems.progressEntries.creator:id,firstname,lastname',
        'racks.items',
    ];

    /** GET /api/v1/projects/{project}/site — tout le chantier, pour l'écran et la copie hors ligne du téléphone. */
    public function show(Project $project): SiteResource
    {
        $this->authorize('viewSite', $project);

        return $this->tree($project);
    }

    public function tree(Project $project): SiteResource
    {
        // Équipements changés pendant la requête : avancement de leurs systèmes à jour avant de répondre
        EquipmentProgress::flush();
        return new SiteResource($project->load(self::TREE)->loadCount('receptionReports'));
    }

    // --- Bâtiments, niveaux, pièces --------------------------------------------------------

    public function storeBuilding(Request $request, Project $project): SiteResource
    {
        $this->authorizeCreate($request, $project);
        $project->buildings()->create($this->place($request) + ['position' => $project->buildings()->max('position') + 1]);

        return $this->tree($project);
    }

    public function updateBuilding(Request $request, Building $building): SiteResource
    {
        $this->authorize('manageSite', $building->project);
        $building->update($this->place($request, false));

        return $this->tree($building->project);
    }

    public function destroyBuilding(Building $building): SiteResource
    {
        $this->authorize('deleteSite', $building->project);
        $building->delete();

        return $this->tree($building->project);
    }

    public function storeLevel(Request $request, Building $building): SiteResource
    {
        $this->authorizeCreate($request, $building->project);
        $building->levels()->create($this->place($request) + ['position' => $building->levels()->max('position') + 1]);

        return $this->tree($building->project);
    }

    /**
     * POST /buildings/{building}/levels/generate — crée d'un coup les niveaux du bâtiment :
     * basements (sous-sols), ground (rez-de-chaussée), floors (étages), roof (toiture), style short|long.
     * Les niveaux déjà présents (même nom) sont gardés ; si tous les niveaux sont reconnus, ils sont remis dans l'ordre.
     */
    public function generateLevels(Request $request, Building $building): SiteResource
    {
        $this->authorizeCreate($request, $building->project);
        $data = $request->validate([
            'basements' => ['sometimes', 'integer', 'min:0', 'max:'.LevelNames::MAX_BASEMENTS],
            'ground' => ['sometimes', 'boolean'],
            'floors' => ['sometimes', 'integer', 'min:0', 'max:'.LevelNames::MAX_FLOORS],
            'roof' => ['sometimes', 'boolean'],
            'style' => ['sometimes', 'in:short,long'],
        ], [], ['basements' => 'sous-sols', 'floors' => 'étages', 'roof' => 'toiture', 'ground' => 'rez-de-chaussée']);
        $names = LevelNames::generate((int) ($data['basements'] ?? 0), (bool) ($data['ground'] ?? true), (int) ($data['floors'] ?? 0), (bool) ($data['roof'] ?? false), $data['style'] ?? 'short');
        abort_if($names === [], 422, 'Indiquez au moins un niveau à créer.');

        DB::transaction(function () use ($building, $names) {
            $existing = $building->levels()->get();
            $known = $existing->map(fn (Level $l) => mb_strtolower(trim($l->name)))->all();
            $position = (int) $existing->max('position');
            foreach ($names as $name) {
                if (in_array(mb_strtolower($name), $known, true)) {
                    continue;
                }
                $building->levels()->create(['name' => $name, 'position' => ++$position]);
            }
            // Tous reconnus (RDC, R+2, SS1…) : ordre du bâtiment, du plus bas au plus haut
            $levels = $building->levels()->get();
            if ($levels->every(fn (Level $l) => LevelNames::rank($l->name) !== null)) {
                $levels->sortBy(fn (Level $l) => [LevelNames::rank($l->name), $l->id])->values()
                    ->each(fn (Level $l, int $i) => (int) $l->position === $i + 1 ? null : $l->update(['position' => $i + 1]));
            }
        });

        return $this->tree($building->project);
    }

    /** Crée d'un coup des locaux sur des niveaux du bâtiment ; ceux qui existent déjà (même nom) sont gardés. */
    public function generateRooms(Request $request, Building $building): SiteResource
    {
        $this->authorizeCreate($request, $building->project);
        $data = $request->validate([
            'level_ids' => ['required', 'array', 'min:1'],
            'level_ids.*' => ['integer', 'distinct', Rule::exists('levels', 'id')->where('building_id', $building->id)],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:100'],
            'names' => ['sometimes', 'array', 'max:'.RoomNames::MAX_NAMES],
            'names.*' => ['string', 'max:100'],
            'count' => ['sometimes', 'integer', 'min:0', 'max:'.RoomNames::MAX_PER_LEVEL],
            'start' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'numbering' => ['sometimes', 'in:simple,level'],
        ], [], ['level_ids' => 'niveaux', 'level_ids.*' => 'niveau', 'names' => 'locaux non numérotés', 'names.*' => 'local', 'prefix' => 'nom', 'count' => 'nombre de locaux', 'start' => 'premier numéro', 'numbering' => 'numérotation']);

        abort_if(RoomNames::clean($data['names'] ?? []) === [] && (int) ($data['count'] ?? 0) === 0, 422, 'Choisissez des locaux à créer.');

        $created = DB::transaction(function () use ($building, $data) {
            $created = 0;
            foreach ($building->levels()->whereIn('id', $data['level_ids'])->with('rooms')->get() as $level) {
                $known = $level->rooms->map(fn ($r) => mb_strtolower(trim($r->name)))->all();
                $position = (int) $level->rooms->max('position');
                $names = RoomNames::generate($level->name, (string) ($data['prefix'] ?? ''), (int) ($data['count'] ?? 0), (int) ($data['start'] ?? 1), $data['numbering'] ?? 'simple', $data['names'] ?? []);
                foreach ($names as $name) {
                    if (in_array(mb_strtolower($name), $known, true) || mb_strlen($name) > 255) {
                        continue;
                    }
                    $level->rooms()->create(['name' => $name, 'position' => ++$position]);
                    $known[] = mb_strtolower($name);
                    $created++;
                }
            }

            return $created;
        });
        abort_if($created === 0, 422, 'Ces locaux existent déjà.');

        return $this->tree($building->project);
    }

    public function updateLevel(Request $request, Level $level): SiteResource
    {
        $project = $level->building->project;
        $this->authorize('manageSite', $project);
        $level->update($this->place($request, false));

        return $this->tree($project);
    }

    public function destroyLevel(Level $level): SiteResource
    {
        $project = $level->building->project;
        $this->authorize('deleteSite', $project);
        $level->delete();

        return $this->tree($project);
    }

    public function storeRoom(Request $request, Level $level): SiteResource
    {
        $project = $level->building->project;
        $this->authorizeCreate($request, $project);
        $level->rooms()->create($this->place($request) + ['position' => $level->rooms()->max('position') + 1]);

        return $this->tree($project);
    }

    public function updateRoom(Request $request, Room $room): SiteResource
    {
        $project = $room->level->building->project;
        $this->authorize('manageSite', $project);
        $room->update($this->place($request, false));

        return $this->tree($project);
    }

    public function destroyRoom(Room $room): SiteResource
    {
        $project = $room->level->building->project;
        $this->authorize('deleteSite', $project);
        $room->delete();

        return $this->tree($project);
    }

    // --- Catalogue des systèmes ----------------------------------------------------------

    /** GET /api/v1/systems — pour qui voit un chantier. */
    public function systems(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny(['sites.view', 'sites.view.own']), 403, "Vous n'avez pas le droit de faire cette action.");

        return response()->json(['data' => System::query()->withCount('documents')->orderBy('name')->get()
            ->map(fn (System $s) => [...$s->only(['id', 'name', 'icon', 'description']), 'documents_count' => (int) $s->documents_count])]);
    }

    public function storeSystem(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('sites.create'), 403, "Vous n'avez pas le droit de faire cette action.");
        $system = System::create($this->systemData($request, true));

        return response()->json(['data' => $system->only(['id', 'name', 'icon', 'description'])], 201);
    }

    public function updateSystem(Request $request, System $system): JsonResponse
    {
        abort_unless($request->user()->can('sites.update'), 403, "Vous n'avez pas le droit de faire cette action.");
        $system->update($this->systemData($request, false));

        return response()->json(['data' => $system->only(['id', 'name', 'icon', 'description'])]);
    }

    public function destroySystem(Request $request, System $system): JsonResponse
    {
        abort_unless($request->user()->can('sites.delete'), 403, "Vous n'avez pas le droit de faire cette action.");
        $system->delete();

        return response()->json(['message' => 'Système retiré du catalogue.']);
    }

    private function authorizeCreate(Request $request, Project $project): void
    {
        abort_unless($request->user()->can('sites.create'), 403, "Vous n'avez pas le droit de faire cette action.");
        $this->authorize('manageSite', $project);
    }

    private function place(Request $request, bool $creating = true): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'position' => ['sometimes', 'integer', 'min:0'],
        ], [], ['name' => 'nom', 'description' => 'description']);
    }

    private function systemData(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:60'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ], [], ['name' => 'nom', 'icon' => 'icône']);
    }
}
