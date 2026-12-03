<?php

namespace App\Support;

/**
 * Arbre d'une visite de chantier : nettoyage des nœuds reçus (hors ligne, sans garantie d'ordre) et passage au
 * devis. Une branche (nœud sans article ni quantité) devient une section, titrée par son chemin
 * (« Vidéosurveillance — RDC ») ; un nœud avec un article ou une quantité devient une ligne de la section de
 * sa branche. Les lignes posées directement sous le centre vont dans la section « Divers ».
 */
final class SiteSurveyTree
{
    public const MAX_NODES = 1000;

    public const LOOSE_SECTION = 'Divers';

    /**
     * Nœuds propres : identifiants uniques, parent connu (sinon rattaché au centre), sans boucle, positions entières.
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    public static function normalize(array $nodes): array
    {
        $clean = [];
        foreach ($nodes as $i => $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id === '' || isset($clean[$id])) {
                continue;
            }
            $quantity = $n['quantity'] ?? null;
            $clean[$id] = [
                'id' => $id,
                'parent_id' => isset($n['parent_id']) && $n['parent_id'] !== '' ? (string) $n['parent_id'] : null,
                'label' => trim((string) ($n['label'] ?? '')),
                'notes' => isset($n['notes']) && trim((string) $n['notes']) !== '' ? (string) $n['notes'] : null,
                'article_id' => isset($n['article_id']) ? (int) $n['article_id'] : null,
                'quantity' => $quantity === null || $quantity === '' ? null : (float) $quantity,
                'unit' => isset($n['unit']) && $n['unit'] !== '' ? (string) $n['unit'] : null,
                'color' => isset($n['color']) && $n['color'] !== '' ? (string) $n['color'] : null,
                'position' => (int) ($n['position'] ?? $i),
            ];
        }
        foreach ($clean as $id => $n) {
            if ($n['parent_id'] !== null && (! isset($clean[$n['parent_id']]) || $n['parent_id'] === $id)) {
                $clean[$id]['parent_id'] = null;
            }
        }
        // Boucles (A → B → A) : le premier nœud rencontré deux fois est rattaché au centre
        foreach (array_keys($clean) as $id) {
            $seen = [];
            $cur = $id;
            while ($cur !== null) {
                if (isset($seen[$cur])) {
                    $clean[$cur]['parent_id'] = null;
                    break;
                }
                $seen[$cur] = true;
                $cur = $clean[$cur]['parent_id'];
            }
        }

        return array_values($clean);
    }

    public static function isItem(array $node): bool
    {
        return $node['article_id'] !== null || $node['quantity'] !== null;
    }

    /**
     * Sections du devis, dans l'ordre de la carte : `[['title' => …, 'lines' => [nœud, …]], …]`.
     *
     * @return array<int, array{title: string, lines: array<int, array<string, mixed>>}>
     */
    public static function sections(array $nodes): array
    {
        $children = [];
        foreach ($nodes as $n) {
            $children[$n['parent_id'] ?? ''][] = $n;
        }
        foreach ($children as &$list) {
            usort($list, fn ($a, $b) => $a['position'] <=> $b['position']);
        }
        unset($list);

        $sections = [];
        $walk = function (?string $parent, array $path) use (&$walk, &$sections, $children) {
            foreach ($children[$parent ?? ''] ?? [] as $n) {
                if (self::isItem($n)) {
                    $title = $path ? implode(' — ', $path) : self::LOOSE_SECTION;
                    $sections[$title] ??= ['title' => $title, 'lines' => []];
                    $sections[$title]['lines'][] = $n;
                    $walk($n['id'], $path);
                } else {
                    $walk($n['id'], [...$path, $n['label'] !== '' ? $n['label'] : 'Sans titre']);
                }
            }
        };
        $walk(null, []);

        return array_values($sections);
    }
}
