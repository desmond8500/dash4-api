<?php

namespace App\Support;

use App\Enums\EquipmentStatus;
use App\Models\Equipment;
use App\Models\InstalledSystem;
use App\Models\Level;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Systèmes du chantier pour le PDF : `merged` (fusionné : par système, une ligne par article ou
 * équipement, quantités additionnées) et `levels` (détaillé par niveau : bâtiment › niveau, chaque
 * équipement avec sa pièce, son système et son état, puis le total du niveau). Sans les équipements
 * retirés. Aucun prix.
 */
class SystemsReport
{
    public const MODES = ['both', 'merged', 'levels'];

    /**
     * @return array{systems: list<array{id: int, name: string, count: int}>, merged: list<array{system: string, rows: list<array<string, mixed>>}>|null, levels: list<array<string, mixed>>|null}
     */
    public static function data(Project $project, ?int $systemId = null, string $mode = 'both'): array
    {
        $systems = InstalledSystem::query()->where('project_id', $project->id)
            ->when($systemId, fn ($q) => $q->whereKey($systemId))
            ->orderBy('position')->orderBy('id')->get(['id', 'name', 'position']);
        $equipment = Equipment::query()->whereIn('installed_system_id', $systems->pluck('id'))
            ->where('status', '!=', EquipmentStatus::Removed->value)
            ->with('article:id,designation,reference')
            ->orderBy('position')->orderBy('id')->get();
        $names = $systems->pluck('name', 'id');
        $levels = Level::query()->whereIn('id', $equipment->pluck('level_id')->filter()->unique())
            ->with(['building:id,name,position', 'rooms:id,level_id,name,position'])->get();
        $rooms = $levels->flatMap->rooms->keyBy('id');

        return [
            'systems' => $systems->map(fn (InstalledSystem $s) => [
                'id' => $s->id, 'name' => $s->name, 'count' => (int) $equipment->where('installed_system_id', $s->id)->sum('quantity'),
            ])->values()->all(),
            'merged' => in_array($mode, ['both', 'merged'], true)
                ? $systems->map(fn (InstalledSystem $s) => ['system' => $s->name, 'rows' => self::merge($equipment->where('installed_system_id', $s->id))])
                    ->filter(fn ($g) => $g['rows'] !== [])->values()->all()
                : null,
            'levels' => in_array($mode, ['both', 'levels'], true) ? self::byLevel($equipment, $levels, $rooms, $names) : null,
        ];
    }

    /**
     * Une ligne par article (sinon par nom et modèle), quantités additionnées.
     *
     * @param  Collection<int, Equipment>  $items
     * @return list<array{designation: string, reference: ?string, quantity: int}>
     */
    public static function merge(Collection $items, ?Collection $names = null): array
    {
        return $items
            ->groupBy(fn (Equipment $e) => ($names ? $e->installed_system_id.'|' : '').($e->article_id ? "a{$e->article_id}" : 'n'.mb_strtolower(trim($e->name)).'|'.mb_strtolower((string) $e->model)))
            ->map(function (Collection $same) use ($names) {
                /** @var Equipment $e */
                $e = $same->first();

                return [
                    'system' => $names ? ($names[$e->installed_system_id] ?? '') : null,
                    'designation' => $e->article?->designation ?? $e->name,
                    'reference' => $e->article?->reference ?? $e->model,
                    'quantity' => (int) $same->sum('quantity'),
                ];
            })->values()->all();
    }

    /**
     * @param  Collection<int, Equipment>  $equipment
     * @param  Collection<int, Level>  $levels
     * @param  Collection<int, \App\Models\Room>  $rooms
     * @param  Collection<int, string>  $names
     * @return list<array{title: string, rows: list<array<string, mixed>>, totals: list<array<string, mixed>>}>
     */
    private static function byLevel(Collection $equipment, Collection $levels, Collection $rooms, Collection $names): array
    {
        $line = fn (Equipment $e, string $place) => [
            'place' => $place,
            'system' => $names[$e->installed_system_id] ?? '',
            'designation' => $e->name,
            'reference' => $e->article?->reference ?? $e->model,
            'serial' => $e->serial_number,
            'quantity' => (int) $e->quantity,
            'status' => $e->status->label(),
            'child' => (bool) $e->parent_id,
        ];
        $sections = [];
        $ordered = $levels->groupBy('building_id')
            ->sortBy(fn ($group) => [$group->first()->building?->position ?? 0, $group->first()->building_id])
            ->flatMap(fn ($group) => BuildingSynoptic::ordered($group)->reverse()->values());
        foreach ($ordered as $level) {
            $inLevel = $equipment->where('level_id', $level->id)
                ->sortBy(fn (Equipment $e) => [$e->room_id ? ($rooms[$e->room_id]?->position ?? 0) : -1, $e->room_id ?? 0, $names->keys()->search($e->installed_system_id), $e->position, $e->id]);
            $sections[] = [
                'title' => trim(($level->building?->name ? $level->building->name.' › ' : '').$level->name),
                'rows' => $inLevel->map(fn (Equipment $e) => $line($e, $e->room_id ? ($rooms[$e->room_id]?->name ?? 'Pièce') : 'Sur le niveau'))->values()->all(),
                'totals' => self::merge($inLevel->values(), $names),
            ];
        }
        $unplaced = $equipment->whereNull('level_id');
        if ($unplaced->isNotEmpty()) {
            $sections[] = [
                'title' => 'Sans emplacement',
                'rows' => $unplaced->map(fn (Equipment $e) => $line($e, '—'))->values()->all(),
                'totals' => self::merge($unplaced->values(), $names),
            ];
        }

        return $sections;
    }
}
