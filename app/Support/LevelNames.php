<?php

namespace App\Support;

/**
 * Noms des niveaux d'un bâtiment générés d'un coup : sous-sols, rez-de-chaussée, étages, toiture.
 * Deux styles : court (SS2, SS1, RDC, R+1, Terrasse) ou long (Sous-sol 2, Rez-de-chaussée, 1er étage, Toiture-terrasse).
 * Même logique que `levelNames` de @dash4/shared (aperçu dans les applications).
 */
class LevelNames
{
    public const MAX_BASEMENTS = 10;

    public const MAX_FLOORS = 80;

    /** Du plus bas au plus haut. @return list<string> */
    public static function generate(int $basements, bool $ground, int $floors, bool $roof, string $style = 'short'): array
    {
        $long = $style === 'long';
        $names = [];
        for ($i = $basements; $i >= 1; $i--) {
            $names[] = $long ? "Sous-sol $i" : "SS$i";
        }
        if ($ground) {
            $names[] = $long ? 'Rez-de-chaussée' : 'RDC';
        }
        for ($i = 1; $i <= $floors; $i++) {
            $names[] = $long ? ($i === 1 ? '1er étage' : "{$i}e étage") : "R+$i";
        }
        if ($roof) {
            $names[] = $long ? 'Toiture-terrasse' : 'Terrasse';
        }

        return $names;
    }

    /**
     * Rang d'un niveau reconnu par son nom (sous-sol négatif, RDC 0, étage n, toiture tout en haut), sinon null.
     * Sert à remettre les niveaux dans l'ordre du bâtiment après une génération.
     */
    public static function rank(string $name): ?float
    {
        $n = mb_strtolower(trim($name));
        $n = str_replace(['é', 'è', 'ê'], 'e', $n);
        if (preg_match('/^(?:ss|s-s|sous-sol|sous sol)\s*-?\s*(\d+)$/u', $n, $m)) {
            return -(float) $m[1];
        }
        if (in_array($n, ['ss', 'sous-sol', 'sous sol'], true)) {
            return -1.0;
        }
        if (in_array($n, ['rdc', 'rez-de-chaussee', 'rez de chaussee', 'r+0', 'r0'], true)) {
            return 0.0;
        }
        if (in_array($n, ['mezzanine', 'entresol'], true)) {
            return 0.5;
        }
        if (preg_match('/^r\s*\+\s*(\d+)$/u', $n, $m) || preg_match('/^(\d+)\s*(?:er|e|eme|ème)?\s*etage$/u', $n, $m) || preg_match('/^etage\s*(\d+)$/u', $n, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/^(?:terrasse|toiture|toit|toiture-terrasse|toiture terrasse|combles)$/u', $n)) {
            return 1000.0;
        }

        return null;
    }
}
