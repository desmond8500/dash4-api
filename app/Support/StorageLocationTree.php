<?php

namespace App\Support;

use App\Models\StorageLocation;
use Illuminate\Support\Collection;

/**
 * Arbre des emplacements du stock (peu nombreux) : chargé une fois, oublié à chaque modification d'un emplacement.
 * Chemins « Magasin › Armoire A › Étagère 2 », parents, descendants, profondeur.
 */
class StorageLocationTree
{
    public const SEPARATOR = ' › ';

    public const MAX_DEPTH = 8;

    /** @var Collection<int, object{id: int, name: string, parent_id: int|null}>|null */
    private static ?Collection $nodes = null;

    public static function forget(): void
    {
        self::$nodes = null;
    }

    /** @return Collection<int, object{id: int, name: string, parent_id: int|null}> */
    public static function nodes(): Collection
    {
        return self::$nodes ??= StorageLocation::query()->toBase()->whereNull('deleted_at')->get(['id', 'name', 'parent_id'])->keyBy('id');
    }

    /** Emplacement puis ses parents jusqu'à la racine (sans boucle même si les données en avaient une). */
    public static function lineage(?int $id): array
    {
        $out = [];
        $nodes = self::nodes();
        while ($id !== null && isset($nodes[$id]) && ! isset($out[$id]) && count($out) <= self::MAX_DEPTH * 2) {
            $out[$id] = $nodes[$id];
            $id = $nodes[$id]->parent_id !== null ? (int) $nodes[$id]->parent_id : null;
        }

        return array_values($out);
    }

    /** Parents, de la racine au parent direct. @return list<array{id: int, name: string}> */
    public static function ancestors(int $id): array
    {
        return array_map(fn ($n) => ['id' => (int) $n->id, 'name' => $n->name], array_reverse(array_slice(self::lineage($id), 1)));
    }

    public static function path(?int $id): ?string
    {
        $lineage = self::lineage($id);

        return $lineage ? implode(self::SEPARATOR, array_map(fn ($n) => $n->name, array_reverse($lineage))) : null;
    }

    /** 0 pour un emplacement à la racine. */
    public static function depth(int $id): int
    {
        return max(0, count(self::lineage($id)) - 1);
    }

    /** L'emplacement et tous ceux rangés dedans, à tous les niveaux. @return list<int> */
    public static function descendantIds(int $id): array
    {
        $children = self::nodes()->groupBy(fn ($n) => (int) ($n->parent_id ?? 0));
        $out = [];
        $queue = [$id];
        while ($queue) {
            $current = array_shift($queue);
            if (isset($out[$current])) {
                continue;
            }
            $out[$current] = true;
            foreach ($children[$current] ?? [] as $child) {
                $queue[] = (int) $child->id;
            }
        }

        return array_keys($out);
    }

    /** Hauteur du sous-arbre (0 : aucun emplacement dedans). */
    public static function height(int $id): int
    {
        $children = self::nodes()->where('parent_id', $id);

        return $children->isEmpty() ? 0 : 1 + $children->max(fn ($c) => self::height((int) $c->id));
    }

    /** Ids des emplacements dont le chemin contient le texte. @return list<int> */
    public static function matching(string $term): array
    {
        $term = mb_strtolower(trim($term));

        return self::nodes()->keys()->filter(fn ($id) => str_contains(mb_strtolower((string) self::path((int) $id)), $term))->map(fn ($id) => (int) $id)->values()->all();
    }
}
