<?php

namespace App\Support\BrandHub;

/**
 * Annotations des maquettes (public/annotations.json du Brand Hub) : ce que l'intégration dans Dash4 a fait,
 * ce qui diffère de la maquette, les données qui n'existent pas, les demandes de mise à jour des maquettes.
 * Le fichier est public : jamais de données clients ni de secret.
 */
final class Annotations
{
    public const PATH = 'public/annotations.json';

    /** implemented : intégré ; deviation : Dash4 diffère de la maquette ; missing-data : donnée absente de Dash4 ; request : maquette à créer ou à modifier */
    public const KINDS = ['implemented', 'deviation', 'missing-data', 'request'];

    public const STATUSES = ['open', 'resolved', 'wont-fix'];

    private const KNOWN = ['asset_id', 'scope', 'kind', 'status', 'title', 'body', 'dash4', 'author'];

    /**
     * @return array<string, mixed> annotation normalisée (sans id ni dates)
     */
    public static function validate(mixed $raw): array
    {
        if (! is_array($raw) || (array_is_list($raw) && $raw !== [])) {
            throw BrandHubException::invalid('INVALID_ANNOTATION', 'Annotation attendue sous forme d\'objet JSON.');
        }
        $errors = [];
        $err = function (string $field, string $message) use (&$errors) {
            $errors[] = ['field' => $field, 'message' => $message];
        };
        foreach (array_keys($raw) as $key) {
            if (! in_array($key, self::KNOWN, true)) {
                $err((string) $key, 'Champ inconnu.');
            }
        }

        $assetId = $raw['asset_id'] ?? null;
        if ($assetId !== null && (! is_string($assetId) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $assetId))) {
            $err('asset_id', 'Identifiant de maquette (chaîne) ou null pour une remarque générale.');
        }
        $scope = $raw['scope'] ?? [];
        if (! is_array($scope) || array_diff(array_keys($scope), ['studio', 'platform', 'screen', 'theme'])) {
            $err('scope', 'Objet facultatif : studio, platform, screen, theme.');
        } else {
            foreach ($scope as $k => $v) {
                if (! is_string($v) || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $v)) {
                    $err("scope.$k", 'Slug attendu.');
                }
            }
        }
        if ($assetId === null && $scope === []) {
            $err('asset_id', 'Indiquer la maquette (asset_id) ou au moins un périmètre (scope).');
        }
        if (! in_array($raw['kind'] ?? null, self::KINDS, true)) {
            $err('kind', 'Valeur attendue : '.implode(', ', self::KINDS).'.');
        }
        $status = $raw['status'] ?? 'open';
        if (! in_array($status, self::STATUSES, true)) {
            $err('status', 'Valeur attendue : '.implode(', ', self::STATUSES).'.');
        }
        $title = $raw['title'] ?? null;
        if (! is_string($title) || trim($title) === '' || mb_strlen($title) > 160) {
            $err('title', 'Titre de 1 à 160 caractères.');
        }
        $body = $raw['body'] ?? '';
        if (! is_string($body) || mb_strlen($body) > 4000) {
            $err('body', 'Texte de 4 000 caractères au plus.');
        }
        $dash4 = $raw['dash4'] ?? null;
        if ($dash4 !== null && (! is_array($dash4) || array_diff(array_keys($dash4), ['repo', 'version', 'commit', 'page']))) {
            $err('dash4', 'Objet facultatif : repo, version, commit, page.');
        }
        $author = $raw['author'] ?? null;
        if ($author !== null && (! is_string($author) || mb_strlen($author) > 60)) {
            $err('author', '60 caractères au plus.');
        }
        if ($errors) {
            throw BrandHubException::invalid('INVALID_ANNOTATION', 'Annotation invalide.', $errors);
        }

        return array_filter([
            'asset_id' => $assetId,
            'scope' => $scope ?: null,
            'kind' => $raw['kind'],
            'status' => $status,
            'title' => trim($title),
            'body' => trim($body),
            'dash4' => $dash4,
            'author' => $author,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Prochain identifiant : ann-0001, ann-0002… */
    public static function nextId(array $annotations): string
    {
        $max = 0;
        foreach ($annotations as $a) {
            if (preg_match('/^ann-(\d+)$/', (string) ($a['id'] ?? ''), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return sprintf('ann-%04d', $max + 1);
    }

    /** Filtre une liste d'annotations (asset_id, kind, status, studio, platform). */
    public static function filter(array $annotations, array $filters): array
    {
        return array_values(array_filter($annotations, function ($a) use ($filters) {
            foreach (['asset_id', 'kind', 'status'] as $f) {
                if (isset($filters[$f]) && ($a[$f] ?? null) !== $filters[$f]) {
                    return false;
                }
            }
            foreach (['studio', 'platform'] as $f) {
                if (isset($filters[$f]) && ($a['scope'][$f] ?? null) !== $filters[$f]) {
                    return false;
                }
            }

            return true;
        }));
    }

    public static function encode(array $annotations): string
    {
        return json_encode(array_values($annotations), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}
