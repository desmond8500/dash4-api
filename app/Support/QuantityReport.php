<?php

namespace App\Support;

use App\Models\Level;
use App\Models\Quantity;
use App\Models\QuantityRow;
use Illuminate\Support\Collection;

/**
 * Quantitatif de chantier pour le PDF : `merged` (fusionné, une ligne par article, quantités additionnées)
 * et `levels` (détaillé par niveau : bâtiment › niveau, ligne par pièce, puis total du niveau). Aucun prix.
 */
class QuantityReport
{
    public const MODES = ['both', 'merged', 'levels'];

    /** @return array{merged: list<array<string, mixed>>|null, levels: list<array<string, mixed>>|null, places: int} */
    public static function data(Quantity $quantity, string $mode = 'both'): array
    {
        $quantity->loadMissing(['rows.article:id,designation,reference,unit', 'project.client']);
        $rows = $quantity->rows;
        $levelIds = $rows->pluck('level_id')->filter()->unique();
        $levels = Level::query()->whereIn('id', $levelIds)->with(['building:id,name,position', 'rooms:id,level_id,name,position'])->get();
        $rooms = $levels->flatMap->rooms->keyBy('id');

        return [
            'merged' => in_array($mode, ['both', 'merged'], true) ? self::merge($rows) : null,
            'levels' => in_array($mode, ['both', 'levels'], true) ? self::byLevel($rows, $levels, $rooms) : null,
            'places' => $rows->map(fn (QuantityRow $r) => $r->room_id ? "r{$r->room_id}" : ($r->level_id ? "l{$r->level_id}" : null))->filter()->unique()->count(),
        ];
    }

    /**
     * Une ligne par article (ou désignation libre), quantités additionnées, dans l'ordre d'apparition.
     *
     * @param  Collection<int, QuantityRow>  $rows
     * @return list<array{designation: string, reference: ?string, unit: ?string, quantity: float}>
     */
    public static function merge(Collection $rows): array
    {
        return $rows
            ->groupBy(fn (QuantityRow $r) => $r->article_id ? "a{$r->article_id}" : 'd'.mb_strtolower(trim($r->designation)).'|'.mb_strtolower((string) $r->unit))
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'designation' => $first->article?->designation ?? $first->designation,
                    'reference' => $first->article?->reference,
                    'unit' => $first->unit ?? $first->article?->unit,
                    'quantity' => (float) $group->sum('quantity'),
                ];
            })->values()->all();
    }

    /**
     * Par bâtiment puis niveau (du plus bas au plus haut), chaque ligne avec sa pièce (« Sur le niveau »
     * sans pièce), puis le total du niveau. Les lignes sans emplacement finissent dans « Sans emplacement ».
     *
     * @param  Collection<int, QuantityRow>  $rows
     * @param  Collection<int, Level>  $levels
     * @param  Collection<int, \App\Models\Room>  $rooms
     * @return list<array{title: string, rows: list<array<string, mixed>>, totals: list<array<string, mixed>>}>
     */
    private static function byLevel(Collection $rows, Collection $levels, Collection $rooms): array
    {
        $sections = [];
        $ordered = $levels->groupBy('building_id')
            ->sortBy(fn ($group) => [$group->first()->building?->position ?? 0, $group->first()->building_id])
            ->flatMap(fn ($group) => BuildingSynoptic::ordered($group)->reverse()->values());
        foreach ($ordered as $level) {
            $inLevel = $rows->where('level_id', $level->id)
                ->sortBy(fn (QuantityRow $r) => [$r->room_id ? ($rooms[$r->room_id]?->position ?? 0) : -1, $r->room_id ?? 0, $r->position, $r->id]);
            $sections[] = [
                'title' => trim(($level->building?->name ? $level->building->name.' › ' : '').$level->name),
                'rows' => $inLevel->map(fn (QuantityRow $r) => self::line($r, $r->room_id ? ($rooms[$r->room_id]?->name ?? 'Pièce') : 'Sur le niveau'))->values()->all(),
                'totals' => self::merge($inLevel->values()),
            ];
        }
        $unplaced = $rows->whereNull('level_id');
        if ($unplaced->isNotEmpty()) {
            $sections[] = [
                'title' => 'Sans emplacement',
                'rows' => $unplaced->map(fn (QuantityRow $r) => self::line($r, '—'))->values()->all(),
                'totals' => self::merge($unplaced->values()),
            ];
        }

        return $sections;
    }

    /** @return array{place: string, designation: string, reference: ?string, unit: ?string, quantity: float, description: ?string} */
    private static function line(QuantityRow $r, string $place): array
    {
        return [
            'place' => $place,
            'designation' => $r->article?->designation ?? $r->designation,
            'reference' => $r->article?->reference,
            'unit' => $r->unit ?? $r->article?->unit,
            'quantity' => (float) $r->quantity,
            'description' => $r->description,
        ];
    }
}
