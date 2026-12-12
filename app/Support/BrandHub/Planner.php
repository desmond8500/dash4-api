<?php

namespace App\Support\BrandHub;

/**
 * Plan de publication : compare les maquettes reçues au catalogue et aux fichiers déjà présents dans le dépôt
 * (empreintes Git de l'arbre courant) puis construit le nouveau catalogue.
 *
 *  - même identifiant, même version, même contenu → inchangé (aucun doublon) ;
 *  - même identifiant, même version, contenu différent → conflit (409) ;
 *  - version supérieure → nouveau fichier, ancien fichier conservé, entrée active mise à jour ;
 *  - version inférieure → conflit ;
 *  - chemin déjà occupé par un autre contenu → conflit.
 * Les entrées non concernées du catalogue et leurs champs sont conservés tels quels.
 */
final class Planner
{
    /** Élément d'une nouvelle maquette (envoi individuel ou manifest-v1). */
    public static function versionedItem(array $meta, array $file, string $abs, ?string $source): array
    {
        $repoPath = AssetMetadata::repoPath($meta, $file['ext']);

        return [
            'id' => $meta['id'],
            'version' => $meta['version'],
            'repo_path' => $repoPath,
            'abs' => $abs,
            'file' => $file,
            'entry' => [
                'id' => $meta['id'],
                'module' => AssetMetadata::moduleLabel($meta),
                'theme' => $meta['theme'],
                'title' => $meta['title'],
                'source' => $source ?? basename($repoPath),
                'path' => substr($repoPath, strlen('public/')),
                'status' => $meta['status'],
                'studio' => $meta['studio'],
                'screen' => $meta['screen'],
                'platform' => $meta['platform'],
                'version' => $meta['version'],
            ] + self::fileFields($file),
        ];
    }

    /** Élément du pack historique (tyto-public-v1) : entrée et chemin conservés, empreinte ajoutée. */
    public static function historicItem(array $entry, array $file, string $abs): array
    {
        return [
            'id' => $entry['id'],
            'version' => $entry['version'] ?? 1,
            'repo_path' => 'public/'.$entry['path'],
            'abs' => $abs,
            'file' => $file,
            'entry' => $entry + self::fileFields($file),
        ];
    }

    private static function fileFields(array $file): array
    {
        return ['sha256' => $file['sha256'], 'mime' => $file['mime'], 'width' => $file['width'], 'height' => $file['height']];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $catalogue  catalogue actuel du dépôt
     * @param  array<string, string>  $tree  chemin du dépôt => empreinte Git du fichier
     * @return array{catalogue: list<array<string, mixed>>, assets: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, writes: array<string, string>, changed: bool}
     */
    public static function plan(array $items, array $catalogue, array $tree, string $publicUrl): array
    {
        $index = [];
        foreach ($catalogue as $i => $entry) {
            if (is_array($entry) && isset($entry['id'])) {
                $index[(string) $entry['id']] = $i;
            }
        }

        $assets = [];
        $conflicts = [];
        $writes = [];
        $changed = false;

        foreach ($items as $item) {
            $id = (string) $item['id'];
            $sha = $item['file']['git_sha'];
            $path = $item['repo_path'];
            $at = $index[$id] ?? null;
            $existing = $at !== null ? $catalogue[$at] : null;
            $action = null;
            $entry = $item['entry'];

            if ($existing !== null) {
                $currentVersion = is_int($existing['version'] ?? null) ? $existing['version'] : 1;
                $currentPath = isset($existing['path']) && is_string($existing['path']) ? 'public/'.$existing['path'] : null;

                if ($item['version'] < $currentVersion) {
                    $conflicts[] = ['id' => $id, 'code' => 'VERSION_CONFLICT', 'message' => "La version active est la $currentVersion ; la version {$item['version']} ne peut pas la remplacer."];

                    continue;
                }

                if ($item['version'] === $currentVersion) {
                    $currentSha = $currentPath ? ($tree[$currentPath] ?? null) : null;
                    if ($currentSha === $sha) {
                        $assets[] = self::asset($id, $currentPath, $item, 'unchanged', $publicUrl);

                        continue;
                    }
                    if ($currentSha !== null) {
                        $conflicts[] = ['id' => $id, 'code' => 'HASH_CONFLICT', 'message' => "La version {$item['version']} existe déjà avec un contenu différent : envoyer une nouvelle version.", 'path' => $currentPath];

                        continue;
                    }
                    // Entrée présente mais fichier absent du dépôt : on le (re)publie
                    $action = 'create';
                    $entry = array_merge($existing, $entry);
                } else {
                    if ($currentPath === $path) {
                        $conflicts[] = ['id' => $id, 'code' => 'PATH_CONFLICT', 'message' => 'La nouvelle version écraserait le fichier de la version précédente.', 'path' => $path];

                        continue;
                    }
                    $action = 'new_version';
                    $previous = is_array($existing['previous_versions'] ?? null) ? $existing['previous_versions'] : [];
                    $previous[] = ['version' => $currentVersion, 'path' => $existing['path'] ?? null];
                    $entry = array_merge($existing, $entry, ['previous_versions' => $previous]);
                }
            } else {
                $action = 'create';
            }

            $occupied = $tree[$path] ?? null;
            if ($occupied !== null && $occupied !== $sha) {
                $conflicts[] = ['id' => $id, 'code' => 'PATH_CONFLICT', 'message' => 'Un autre fichier occupe déjà ce chemin.', 'path' => $path];

                continue;
            }
            if ($occupied === null) {
                $writes[$path] = $item['abs'];
            }

            if ($at !== null) {
                $catalogue[$at] = $entry;
            } else {
                $catalogue[] = $entry;
                $index[$id] = array_key_last($catalogue);
            }
            $changed = true;
            $assets[] = self::asset($id, $path, $item, $action, $publicUrl);
        }

        return ['catalogue' => array_values($catalogue), 'assets' => $assets, 'conflicts' => $conflicts, 'writes' => $writes, 'changed' => $changed];
    }

    private static function asset(string $id, ?string $path, array $item, string $action, string $publicUrl): array
    {
        return [
            'id' => $id,
            'version' => $item['version'],
            'action' => $action,
            'path' => $path,
            'sha256' => $item['file']['sha256'],
            'size' => $item['file']['size'],
            'url' => $path ? $publicUrl.'/'.substr($path, strlen('public/')) : null,
        ];
    }

    public static function encodeCatalogue(array $catalogue): string
    {
        return json_encode($catalogue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}
