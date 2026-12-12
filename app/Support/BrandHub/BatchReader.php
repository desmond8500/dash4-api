<?php

namespace App\Support\BrandHub;

/**
 * Lecture d'une archive extraite selon son format et production des éléments à publier.
 *
 *  - tyto-public-v1 : public/catalogue.json + public/assets/* (pack existant) ; chemins historiques conservés ;
 *  - manifest-v1    : manifest.json + assets/* ; chemins public/assets/<studio>/<platform>/<theme>/<id>-v<version>.<ext>.
 *
 * Une enveloppe d'un seul dossier racine est acceptée (« Pack/public/… »). Toute entrée non reconnue fait échouer le lot.
 */
final class BatchReader
{
    public const FORMATS = ['tyto-public-v1', 'manifest-v1'];

    /**
     * @param  array<string, string>  $files  chemin dans l'archive => fichier extrait
     * @return list<array<string, mixed>> éléments du plan (voir Planner)
     */
    public static function read(string $format, array $files, int $maxImageBytes): array
    {
        $files = self::unwrap($files);

        return $format === 'tyto-public-v1'
            ? self::readPublic($files, $maxImageBytes)
            : self::readManifest($files, $maxImageBytes);
    }

    /** Retire un dossier racine unique qui envelopperait tout le contenu. */
    private static function unwrap(array $files): array
    {
        $roots = array_unique(array_map(fn ($p) => str_contains($p, '/') ? explode('/', $p)[0] : '', array_keys($files)));
        if (count($roots) === 1 && $roots[0] !== '' && ! in_array($roots[0], ['public', 'assets'], true)) {
            $prefix = $roots[0].'/';
            $out = [];
            foreach ($files as $path => $abs) {
                $out[substr($path, strlen($prefix))] = $abs;
            }

            return $out;
        }

        return $files;
    }

    private static function readJson(string $path, string $label): mixed
    {
        $data = json_decode((string) file_get_contents($path), true, 64);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw BrandHubException::invalid('INVALID_'.strtoupper($label), "$label illisible : ".json_last_error_msg().'.');
        }

        return $data;
    }

    private static function readManifest(array $files, int $maxImageBytes): array
    {
        if (! isset($files['manifest.json'])) {
            throw BrandHubException::invalid('MISSING_MANIFEST', 'manifest.json absent à la racine de l\'archive.');
        }
        $manifest = self::readJson($files['manifest.json'], 'manifest');
        if (! is_array($manifest) || ($manifest['schema_version'] ?? null) !== 1 || ! isset($manifest['assets']) || ! is_array($manifest['assets']) || ! array_is_list($manifest['assets'])) {
            throw BrandHubException::invalid('INVALID_MANIFEST', 'manifest.json doit contenir "schema_version": 1 et une liste "assets".');
        }
        if ($manifest['assets'] === []) {
            throw BrandHubException::invalid('EMPTY_BATCH', 'Le manifeste ne déclare aucune maquette.');
        }

        $errors = [];
        $items = [];
        $used = [];
        foreach ($manifest['assets'] as $n => $asset) {
            $where = "assets[$n]";
            $path = is_array($asset) ? ($asset['path'] ?? null) : null;
            if (! is_string($path) || ! str_starts_with($path, 'assets/') || ZipInspector::pathProblem($path)) {
                $errors[] = ['field' => "$where.path", 'message' => 'Chemin attendu sous assets/.'];

                continue;
            }
            if (! isset($files[$path])) {
                $errors[] = ['field' => "$where.path", 'message' => "Fichier absent de l'archive : $path."];

                continue;
            }
            if (isset($used[$path])) {
                $errors[] = ['field' => "$where.path", 'message' => "Fichier déclaré deux fois : $path."];

                continue;
            }
            $used[$path] = true;
            try {
                $meta = AssetMetadata::validate($asset['metadata'] ?? null, "$where.metadata");
                $file = FileInspector::inspect($files[$path], basename($path), null, $maxImageBytes);
                self::checkSha($meta, $file, $path);
                $items[] = Planner::versionedItem($meta, $file, $files[$path], basename($path));
            } catch (BrandHubException $e) {
                $errors[] = ['field' => $where, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details];
            }
        }

        foreach (array_keys($files) as $path) {
            if ($path !== 'manifest.json' && ! isset($used[$path])) {
                $errors[] = ['entry' => $path, 'message' => 'Entrée non reconnue : fichier absent du manifeste.'];
            }
        }

        self::checkDuplicates($items, $errors);
        if ($errors) {
            throw BrandHubException::invalid('INVALID_BATCH', 'Lot refusé : aucune maquette n\'est publiée.', $errors);
        }

        return $items;
    }

    private static function readPublic(array $files, int $maxImageBytes): array
    {
        if (! isset($files['public/catalogue.json'])) {
            throw BrandHubException::invalid('MISSING_CATALOGUE', 'public/catalogue.json absent de l\'archive.');
        }
        $catalogue = self::readJson($files['public/catalogue.json'], 'catalogue');
        if (! is_array($catalogue) || ! array_is_list($catalogue)) {
            throw BrandHubException::invalid('INVALID_CATALOGUE', 'public/catalogue.json doit être une liste d\'entrées.');
        }
        if ($catalogue === []) {
            throw BrandHubException::invalid('EMPTY_BATCH', 'Le catalogue de l\'archive est vide.');
        }

        $errors = [];
        $items = [];
        $used = [];
        foreach ($catalogue as $n => $entry) {
            $where = "catalogue[$n]";
            if (! is_array($entry) || array_is_list($entry)) {
                $errors[] = ['field' => $where, 'message' => 'Entrée non reconnue : objet attendu.'];

                continue;
            }
            $missing = [];
            foreach (['id', 'title', 'path'] as $field) {
                if (! isset($entry[$field]) || ! is_string($entry[$field]) || trim($entry[$field]) === '') {
                    $missing[] = $field;
                }
            }
            if ($missing) {
                $errors[] = ['field' => $where, 'message' => 'Entrée non reconnue : champ(s) texte manquant(s) : '.implode(', ', $missing).'.'];

                continue;
            }
            $path = $entry['path'];
            if (! str_starts_with($path, 'assets/') || ZipInspector::pathProblem($path)) {
                $errors[] = ['field' => "$where.path", 'message' => 'Chemin attendu sous assets/.'];

                continue;
            }
            $zipPath = 'public/'.$path;
            if (! isset($files[$zipPath])) {
                $errors[] = ['field' => "$where.path", 'message' => "Fichier référencé absent de l'archive : $zipPath."];

                continue;
            }
            if (isset($used[$zipPath])) {
                $errors[] = ['field' => "$where.path", 'message' => "Fichier référencé deux fois : $zipPath."];

                continue;
            }
            $used[$zipPath] = true;
            if (isset($entry['version']) && (! is_int($entry['version']) || $entry['version'] < 1)) {
                $errors[] = ['field' => "$where.version", 'message' => 'Entier positif attendu.'];

                continue;
            }
            try {
                $file = FileInspector::inspect($files[$zipPath], basename($path), null, $maxImageBytes);
                if (isset($entry['sha256']) && is_string($entry['sha256']) && strtolower($entry['sha256']) !== $file['sha256']) {
                    throw BrandHubException::invalid('CHECKSUM_MISMATCH', "Empreinte SHA-256 différente du fichier ($path).");
                }
                $items[] = Planner::historicItem($entry, $file, $files[$zipPath]);
            } catch (BrandHubException $e) {
                $errors[] = ['field' => $where, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details];
            }
        }

        foreach (array_keys($files) as $path) {
            if ($path !== 'public/catalogue.json' && ! isset($used[$path])) {
                $errors[] = ['entry' => $path, 'message' => str_starts_with($path, 'public/assets/')
                    ? 'Entrée non reconnue : fichier absent du catalogue.'
                    : 'Entrée non reconnue : seuls public/catalogue.json et public/assets/* sont acceptés.'];
            }
        }

        self::checkDuplicates($items, $errors);
        if ($errors) {
            throw BrandHubException::invalid('INVALID_BATCH', 'Lot refusé : aucune maquette n\'est publiée.', $errors);
        }

        return $items;
    }

    public static function checkSha(array $meta, array $file, string $label): void
    {
        if ($meta['sha256'] !== null && $meta['sha256'] !== $file['sha256']) {
            throw BrandHubException::invalid('CHECKSUM_MISMATCH', "Empreinte SHA-256 différente du fichier reçu ($label).", [['expected' => $meta['sha256'], 'received' => $file['sha256']]]);
        }
    }

    private static function checkDuplicates(array $items, array &$errors): void
    {
        $count = array_count_values(array_map(fn ($i) => $i['id'], $items));
        foreach ($count as $id => $n) {
            if ($n > 1) {
                $errors[] = ['id' => (string) $id, 'message' => 'Identifiant présent plusieurs fois dans le lot.'];
            }
        }
    }
}
