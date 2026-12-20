<?php

namespace App\Support;

/**
 * Locaux (pièces) générés d'un coup sur un niveau.
 * Numérotation simple : Bureau 1, Bureau 2… — par niveau : Bureau 001 au RDC, 101 au R+1, S101 au SS1,
 * M01 en mezzanine, T01 en terrasse ; niveau non reconnu : « Niveau A-01 ».
 * Même logique que `roomNames` de @dash4/shared (aperçu dans les applications).
 */
class RoomNames
{
    public const MAX_PER_LEVEL = 100;

    /** Code du niveau dans un numéro de local. */
    public static function levelCode(string $levelName): string
    {
        $rank = LevelNames::rank($levelName);

        return match (true) {
            $rank === null => trim($levelName).'-',
            $rank === 1000.0 => 'T',
            $rank === 0.5 => 'M',
            $rank < 0 => 'S'.(int) -$rank,
            default => (string) (int) $rank,
        };
    }

    /** @return list<string> */
    public static function generate(string $levelName, string $prefix, int $count, int $start = 1, string $numbering = 'simple'): array
    {
        $count = max(0, min($count, self::MAX_PER_LEVEL));
        $start = max(0, $start);
        $prefix = trim($prefix);
        $names = [];
        for ($n = $start; $n < $start + $count; $n++) {
            $number = $numbering === 'level' ? self::levelCode($levelName).str_pad((string) $n, 2, '0', STR_PAD_LEFT) : (string) $n;
            $names[] = $prefix !== '' ? "$prefix $number" : $number;
        }

        return $names;
    }
}
