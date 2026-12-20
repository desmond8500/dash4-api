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

    public const MAX_NAMES = 50;

    /**
     * Noms non numérotés nettoyés (espaces, vides, doublons sans tenir compte de la casse), comme `cleanRoomNames`.
     *
     * @param  array<int, mixed>  $names
     * @return list<string>
     */
    public static function clean(array $names): array
    {
        $out = [];
        $seen = [];
        foreach ($names as $raw) {
            $name = preg_replace('/\s+/u', ' ', trim((string) $raw));
            $key = mb_strtolower($name);
            if ($name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $name;
        }

        return array_slice($out, 0, self::MAX_NAMES);
    }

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

    /**
     * Locaux d'un niveau : d'abord les noms non numérotés (`$fixed`), puis les locaux numérotés.
     *
     * @param  array<int, string>  $fixed
     * @return list<string>
     */
    public static function generate(string $levelName, string $prefix, int $count, int $start = 1, string $numbering = 'simple', array $fixed = []): array
    {
        $count = max(0, min($count, self::MAX_PER_LEVEL));
        $start = max(0, $start);
        $prefix = trim($prefix);
        $names = self::clean($fixed);
        $known = array_map('mb_strtolower', $names);
        for ($n = $start; $n < $start + $count; $n++) {
            $number = $numbering === 'level' ? self::levelCode($levelName).str_pad((string) $n, 2, '0', STR_PAD_LEFT) : (string) $n;
            $name = $prefix !== '' ? "$prefix $number" : $number;
            if (! in_array(mb_strtolower($name), $known, true)) {
                $names[] = $name;
                $known[] = mb_strtolower($name);
            }
        }

        return $names;
    }
}
