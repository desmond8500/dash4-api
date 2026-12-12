<?php

namespace App\Support\BrandHub;

use ZipArchive;

/**
 * Ouverture sûre d'une archive ZIP : nombre d'entrées, taille décompressée, taux de compression,
 * chemins absolus, « .. », liens symboliques, doublons, archives imbriquées, entrées chiffrées.
 * Extraction par flux en comptant les octets réellement écrits (protection contre les bombes ZIP).
 */
final class ZipInspector
{
    private const NESTED = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'jar', 'apk', 'ipa', 'cab', 'iso', 'dmg'];

    private const JUNK = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];

    /**
     * @return array<string, string> chemin relatif dans l'archive => fichier extrait
     */
    public static function extract(string $zipPath, string $dest, int $maxEntries, int $maxUnzipped, int $maxEntryBytes): array
    {
        if (FileInspector::detect($zipPath) !== 'application/zip' && ! str_starts_with((string) file_get_contents($zipPath, false, null, 0, 4), "PK\x03\x04")) {
            throw BrandHubException::unsupported('UNSUPPORTED_TYPE', 'Le fichier envoyé n\'est pas une archive ZIP.');
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw BrandHubException::unsupported('CORRUPT_ZIP', 'Archive ZIP illisible.');
        }

        try {
            if ($zip->numFiles > $maxEntries) {
                throw BrandHubException::tooLarge("Trop d'entrées dans l'archive ({$zip->numFiles} ; maximum $maxEntries).");
            }

            $entries = [];
            $seen = [];
            $total = 0;
            $errors = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) $stat['name'];

                if (self::isJunk($name)) {
                    continue;
                }
                $problem = self::pathProblem($name);
                if ($problem) {
                    $errors[] = ['entry' => $name, 'message' => $problem];

                    continue;
                }
                if (str_ends_with($name, '/')) {
                    continue; // dossier
                }

                $zip->getExternalAttributesIndex($i, $opsys, $attr);
                if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    $errors[] = ['entry' => $name, 'message' => 'Lien symbolique refusé.'];

                    continue;
                }
                if (($stat['encryption_method'] ?? 0) !== 0) {
                    $errors[] = ['entry' => $name, 'message' => 'Entrée chiffrée refusée.'];

                    continue;
                }
                $key = mb_strtolower($name);
                if (isset($seen[$key])) {
                    $errors[] = ['entry' => $name, 'message' => 'Chemin en double.'];

                    continue;
                }
                $seen[$key] = true;
                if (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::NESTED, true)) {
                    $errors[] = ['entry' => $name, 'message' => 'Archive imbriquée refusée.'];

                    continue;
                }

                $size = (int) $stat['size'];
                if ($size > $maxEntryBytes) {
                    $errors[] = ['entry' => $name, 'message' => sprintf('Fichier trop volumineux (%s ; maximum %s).', FileInspector::human($size), FileInspector::human($maxEntryBytes))];

                    continue;
                }
                $compressed = max(1, (int) $stat['comp_size']);
                if ($size > 1048576 && $size / $compressed > 200) {
                    $errors[] = ['entry' => $name, 'message' => 'Taux de compression anormal (bombe ZIP probable).'];

                    continue;
                }
                $total += $size;
                $entries[$i] = $name;
            }

            if ($total > $maxUnzipped) {
                throw BrandHubException::tooLarge(sprintf('Archive trop volumineuse une fois décompressée (%s ; maximum %s).', FileInspector::human($total), FileInspector::human($maxUnzipped)));
            }
            if ($errors) {
                throw BrandHubException::invalid('UNSAFE_ARCHIVE', 'Archive refusée : entrées dangereuses ou non conformes.', $errors);
            }

            $files = [];
            $written = 0;
            foreach ($entries as $i => $name) {
                $target = $dest.'/'.$name;
                if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0700, true) && ! is_dir(dirname($target))) {
                    throw new \RuntimeException('Dossier temporaire impossible à créer.');
                }
                $in = $zip->getStream($name);
                $out = fopen($target, 'xb');
                if (! $in || ! $out) {
                    throw BrandHubException::unsupported('CORRUPT_ZIP', "Entrée illisible : $name.");
                }
                $entryBytes = 0;
                while (! feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    $entryBytes += strlen($chunk);
                    $written += strlen($chunk);
                    if ($entryBytes > $maxEntryBytes || $written > $maxUnzipped) {
                        fclose($in);
                        fclose($out);
                        throw BrandHubException::tooLarge("Décompression interrompue : taille annoncée dépassée ($name).");
                    }
                    fwrite($out, $chunk);
                }
                fclose($in);
                fclose($out);
                $files[$name] = $target;
            }

            return $files;
        } finally {
            $zip->close();
        }
    }

    public static function isJunk(string $name): bool
    {
        if (in_array('__MACOSX', explode('/', $name), true) || str_starts_with(basename($name), '._')) {
            return true;
        }

        return in_array(basename($name), self::JUNK, true);
    }

    /** Message d'erreur si le chemin est dangereux, sinon null. */
    public static function pathProblem(string $name): ?string
    {
        if ($name === '' || str_contains($name, "\0")) {
            return 'Nom vide ou invalide.';
        }
        if (str_contains($name, '\\')) {
            return 'Barre oblique inverse refusée.';
        }
        if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
            return 'Chemin absolu refusé.';
        }
        foreach (explode('/', rtrim($name, '/')) as $segment) {
            if ($segment === '..' || $segment === '.' || $segment === '') {
                return 'Chemin relatif « .. » ou segment vide refusé.';
            }
        }
        if (strlen($name) > 255) {
            return 'Chemin trop long.';
        }

        return null;
    }
}
