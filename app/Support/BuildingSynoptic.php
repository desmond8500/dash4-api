<?php

namespace App\Support;

use App\Enums\EquipmentStatus;
use App\Models\Building;
use App\Models\Equipment;
use App\Models\InstalledSystem;
use App\Models\Level;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Synoptique d'un bâtiment : ses niveaux du plus haut au plus bas (ligne du sol entre le RDC et les sous-sols),
 * les pièces de chaque niveau, et, au choix, les équipements qui s'y trouvent (regroupés par système,
 * avec leur état). Aucun prix. Utilisé par le PDF `pdf.synoptic`.
 */
class BuildingSynoptic
{
    /** Couleurs des systèmes, dans l'ordre du chantier. */
    public const PALETTE = ['#2563eb', '#dc2626', '#16a34a', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#4d7c0f', '#9333ea', '#ea580c', '#0f766e', '#475569'];

    public const STATUS_COLORS = [
        'planned' => '#6b7280',
        'installed' => '#2563eb',
        'commissioned' => '#16a34a',
        'faulty' => '#dc2626',
        'removed' => '#9ca3af',
    ];

    /**
     * @return array{buildings: list<array>, systems: list<array{id: int, name: string, color: string, count: int}>, outside: list<array>, withEquipment: bool}
     */
    public static function data(Project $project, ?int $buildingId, bool $withEquipment): array
    {
        $project->load(['buildings.levels.rooms', 'installedSystems' => fn ($q) => $q->orderBy('position')->orderBy('id')]);
        $systems = $project->installedSystems->values();
        $colors = $systems->mapWithKeys(fn (InstalledSystem $s, int $i) => [$s->id => self::PALETTE[$i % count(self::PALETTE)]]);
        $names = $systems->mapWithKeys(fn (InstalledSystem $s) => [$s->id => $s->name]);

        $equipment = collect();
        if ($withEquipment) {
            $equipment = Equipment::query()->whereIn('installed_system_id', $systems->pluck('id'))
                ->where('status', '!=', EquipmentStatus::Removed->value)
                ->orderBy('position')->orderBy('id')->get();
        }
        $buildingOfLevel = $project->buildings->flatMap(fn (Building $b) => $b->levels->mapWithKeys(fn (Level $l) => [$l->id => $b->id]));
        $buildingOfSystem = $systems->mapWithKeys(fn (InstalledSystem $s) => [$s->id => $s->building_id]);

        $group = fn (Collection $items) => $items
            ->groupBy(fn (Equipment $e) => $e->installed_system_id.'|'.mb_strtolower($e->name).'|'.mb_strtolower((string) $e->model).'|'.$e->status->value.'|'.($e->parent_id ? 1 : 0))
            ->map(function (Collection $same) use ($colors, $names) {
                /** @var Equipment $e */
                $e = $same->first();

                return [
                    'system_id' => $e->installed_system_id,
                    'system' => $names[$e->installed_system_id] ?? '',
                    'color' => $colors[$e->installed_system_id] ?? '#475569',
                    'name' => $e->name,
                    'model' => $e->model,
                    'quantity' => (int) $same->sum('quantity'),
                    'status' => $e->status->label(),
                    'status_color' => self::STATUS_COLORS[$e->status->value] ?? '#6b7280',
                    'child' => (bool) $e->parent_id,
                ];
            })
            ->sortBy(fn ($g) => [$g['system'], $g['child'], $g['name']])->values()->all();

        $buildings = [];
        foreach ($project->buildings as $b) {
            if ($buildingId !== null && $b->id !== $buildingId) {
                continue;
            }
            $levels = self::ordered($b->levels);
            $rows = [];
            foreach ($levels as $l) {
                $here = $equipment->where('level_id', $l->id);
                $rooms = $l->rooms->map(fn ($r) => [
                    'name' => $r->name,
                    'equipment' => $group($here->where('room_id', $r->id)),
                ])->values()->all();
                $rows[] = [
                    'name' => $l->name,
                    'rank' => LevelNames::rank($l->name),
                    'rooms' => $rooms,
                    // Sur le niveau, sans pièce précise (couloir, parties communes…)
                    'level_equipment' => $group($here->whereNull('room_id')->merge($here->whereNotNull('room_id')->reject(fn ($e) => $l->rooms->contains('id', $e->room_id)))),
                    'count' => (int) $here->sum('quantity'),
                ];
            }
            // Ligne du sol : entre le dernier niveau hors sol et le premier sous-sol, si les noms le disent
            $ground = null;
            foreach ($rows as $i => $row) {
                if ($row['rank'] !== null && $row['rank'] < 0 && $i > 0 && ($rows[$i - 1]['rank'] ?? -1) >= 0) {
                    $ground = $i;
                }
            }
            $inBuilding = $equipment->filter(fn (Equipment $e) => ($e->level_id ? $buildingOfLevel[$e->level_id] ?? null : $buildingOfSystem[$e->installed_system_id] ?? null) === $b->id);
            $buildings[] = [
                'name' => $b->name,
                'description' => $b->description,
                'levels' => $rows,
                'ground' => $ground,
                'rooms_count' => $b->levels->sum(fn ($l) => $l->rooms->count()),
                // Équipements du bâtiment sans niveau (toiture, extérieur, local non décrit…)
                'unplaced' => $group($inBuilding->whereNull('level_id')),
                'count' => (int) $inBuilding->sum('quantity'),
                'systems' => $systems->filter(fn ($s) => $inBuilding->contains('installed_system_id', $s->id))
                    ->map(fn ($s) => ['name' => $s->name, 'color' => $colors[$s->id], 'count' => (int) $inBuilding->where('installed_system_id', $s->id)->sum('quantity')])->values()->all(),
            ];
        }

        // Hors bâtiment : système sans bâtiment et équipement sans niveau (seulement pour tout le chantier)
        $outside = $buildingId === null
            ? $group($equipment->filter(fn (Equipment $e) => ! $e->level_id && ! ($buildingOfSystem[$e->installed_system_id] ?? null)))
            : [];

        return [
            'buildings' => $buildings,
            'outside' => $outside,
            'withEquipment' => $withEquipment,
            'statuses' => collect(EquipmentStatus::cases())->reject(fn ($s) => $s === EquipmentStatus::Removed)
                ->map(fn ($s) => ['label' => $s->label(), 'color' => self::STATUS_COLORS[$s->value]])->values()->all(),
        ];
    }

    /**
     * Version anonyme, à montrer à un tiers (prospect, fournisseur) : bâtiments renommés
     * « Bâtiment 1, 2… », sans description. Niveaux, pièces et équipements gardent leur nom.
     *
     * @param  array<string, mixed>  $data  ce que renvoie data()
     * @return array<string, mixed>
     */
    public static function anonymize(array $data): array
    {
        $data['buildings'] = array_map(
            fn (array $b, int $i) => ['name' => count($data['buildings']) > 1 ? 'Bâtiment '.($i + 1) : 'Bâtiment', 'description' => null] + $b,
            $data['buildings'],
            array_keys($data['buildings']),
        );

        return $data;
    }

    /**
     * Niveaux du plus haut au plus bas : par leur nom quand tous sont reconnus (R+2, RDC, SS1…),
     * sinon l'ordre du chantier à l'envers (les niveaux sont saisis du bas vers le haut).
     *
     * @param  Collection<int, Level>  $levels
     * @return Collection<int, Level>
     */
    public static function ordered(Collection $levels): Collection
    {
        if ($levels->isNotEmpty() && $levels->every(fn (Level $l) => LevelNames::rank($l->name) !== null)) {
            return $levels->sortByDesc(fn (Level $l) => LevelNames::rank($l->name))->values();
        }

        return $levels->sortByDesc(fn (Level $l) => [$l->position, $l->id])->values();
    }
}
