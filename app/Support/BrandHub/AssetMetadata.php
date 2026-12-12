<?php

namespace App\Support\BrandHub;

/**
 * Métadonnées d'une maquette (contrat Upload API v1, § 4).
 * Le statut est toujours celui envoyé : il n'est jamais déduit.
 */
final class AssetMetadata
{
    public const PLATFORMS = ['web', 'mobile', 'shared'];

    public const THEMES = ['mineral-light', 'paper-light', 'dark', 'multi', 'none'];

    public const STATUSES = ['reference', 'draft', 'validated', 'archived'];

    private const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    private const KNOWN = ['id', 'studio', 'screen', 'platform', 'theme', 'title', 'status', 'version', 'sha256', 'module'];

    /**
     * Valide et normalise ; lève une erreur 422 listant tous les champs fautifs.
     *
     * @param  mixed  $raw  tableau décodé depuis le JSON
     * @return array{id: string, studio: string, screen: string, platform: string, theme: string, title: string, status: string, version: int, sha256: ?string, module: ?string}
     */
    public static function validate(mixed $raw, string $where = 'metadata'): array
    {
        if (! is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw BrandHubException::invalid('INVALID_METADATA', "Les métadonnées ($where) doivent être un objet JSON.");
        }

        $errors = [];
        $err = function (string $field, string $message) use (&$errors, $where) {
            $errors[] = ['field' => "$where.$field", 'message' => $message];
        };

        foreach (array_keys($raw) as $key) {
            if (! in_array($key, self::KNOWN, true)) {
                $err((string) $key, 'Champ inconnu.');
            }
        }

        $id = $raw['id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $id)) {
            $err('id', 'Identifiant obligatoire, sous forme de chaîne (lettres, chiffres, « . », « _ », « - », 64 caractères au plus ; les zéros initiaux sont conservés).');
        }

        foreach (['studio', 'screen'] as $field) {
            $v = $raw[$field] ?? null;
            if (! is_string($v) || strlen($v) > 64 || ! preg_match(self::SLUG, $v)) {
                $err($field, 'Slug obligatoire : minuscules, chiffres et tirets (64 caractères au plus).');
            }
        }

        foreach (['platform' => self::PLATFORMS, 'theme' => self::THEMES, 'status' => self::STATUSES] as $field => $allowed) {
            if (! in_array($raw[$field] ?? null, $allowed, true)) {
                $err($field, 'Valeur attendue : '.implode(', ', $allowed).'.');
            }
        }

        $title = $raw['title'] ?? null;
        if (! is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 160) {
            $err('title', 'Titre obligatoire, de 1 à 160 caractères.');
        }

        $version = $raw['version'] ?? null;
        if (! is_int($version) || $version < 1) {
            $err('version', 'Entier positif obligatoire.');
        }

        $sha = $raw['sha256'] ?? null;
        if ($sha !== null && (! is_string($sha) || ! preg_match('/^[0-9a-fA-F]{64}$/', $sha))) {
            $err('sha256', 'Empreinte SHA-256 de 64 caractères hexadécimaux.');
        }

        $module = $raw['module'] ?? null;
        if ($module !== null && (! is_string($module) || trim($module) === '' || mb_strlen($module) > 60)) {
            $err('module', 'Libellé du module de 1 à 60 caractères.');
        }

        if ($errors) {
            throw BrandHubException::invalid('INVALID_METADATA', 'Métadonnées invalides.', $errors);
        }

        return [
            'id' => $id,
            'studio' => $raw['studio'],
            'screen' => $raw['screen'],
            'platform' => $raw['platform'],
            'theme' => $raw['theme'],
            'title' => trim($title),
            'status' => $raw['status'],
            'version' => $version,
            'sha256' => $sha !== null ? strtolower($sha) : null,
            'module' => $module !== null ? trim($module) : null,
        ];
    }

    /** Libellé du module affiché par le catalogue : celui envoyé, sinon le studio (« stock-inventory » → « Stock Inventory »). */
    public static function moduleLabel(array $meta): string
    {
        return $meta['module'] ?? ucwords(str_replace('-', ' ', $meta['studio']));
    }

    /** Chemin dans le dépôt pour une nouvelle maquette : public/assets/<studio>/<platform>/<theme>/<id>-v<version>.<ext> */
    public static function repoPath(array $meta, string $ext): string
    {
        return sprintf('public/assets/%s/%s/%s/%s-v%d.%s', $meta['studio'], $meta['platform'], $meta['theme'], $meta['id'], $meta['version'], $ext);
    }
}
