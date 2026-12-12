<?php

namespace App\Support\BrandHub\Mcp;

use App\Http\Controllers\Api\V1\BrandHub\BrandHubController;
use App\Http\Controllers\Api\V1\BrandHub\BrandHubLibraryController;
use App\Models\BrandHubToken;
use App\Support\BrandHub\Annotations;
use App\Support\BrandHub\AssetMetadata;
use App\Support\BrandHub\BrandHubException;
use App\Support\BrandHub\DeploymentChecker;
use App\Support\BrandHub\FileInspector;
use App\Support\BrandHub\Publisher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Outils MCP du Brand Hub. Chaque outil passe par les contrôleurs de l'API (mêmes contrôles, mêmes erreurs,
 * même idempotence) : le serveur MCP n'est qu'une autre porte d'entrée.
 */
class BrandHubTools
{
    private const IMAGE_MAX = 8 * 1024 * 1024;

    public function __construct(
        private readonly BrandHubController $uploads,
        private readonly BrandHubLibraryController $library,
        private readonly Publisher $publisher,
        private readonly DeploymentChecker $deployments,
    ) {}

    /** Définitions renvoyées par tools/list. */
    public function definitions(): array
    {
        $str = fn (string $d, ?array $enum = null) => array_filter(['type' => 'string', 'description' => $d, 'enum' => $enum]);
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true];
        $metadata = [
            'type' => 'object',
            'description' => 'Métadonnées de la maquette.',
            'properties' => [
                'id' => $str('Identifiant stable, chaîne (zéros initiaux conservés), ex. « 032 ».'),
                'studio' => $str('Slug du studio : minuscules, chiffres, tirets (ex. dashboard, projects, mobile-terrain).'),
                'screen' => $str('Slug de l\'écran (ex. dashboard-overview).'),
                'platform' => $str('Plateforme.', AssetMetadata::PLATFORMS),
                'theme' => $str('Thème.', AssetMetadata::THEMES),
                'title' => $str('Titre, 1 à 160 caractères.'),
                'status' => $str('Statut, jamais déduit : validated seulement si l\'utilisateur l\'a dit.', AssetMetadata::STATUSES),
                'version' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Version ; augmenter pour remplacer une maquette publiée.'],
                'module' => $str('Libellé du module affiché (facultatif ; à défaut, le studio).'),
                'sha256' => $str('Empreinte SHA-256 du fichier (facultatif, vérifiée).'),
            ],
            'required' => ['id', 'studio', 'screen', 'platform', 'theme', 'title', 'status', 'version'],
        ];

        return [
            [
                'name' => 'list_mockups',
                'title' => 'Lister les maquettes',
                'description' => 'Maquettes publiées dans le Brand Hub, avec leur adresse et le nombre d\'annotations ouvertes. Filtres facultatifs.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'studio' => $str('Slug du studio.'), 'platform' => $str('Plateforme.', AssetMetadata::PLATFORMS),
                    'theme' => $str('Thème.', AssetMetadata::THEMES), 'status' => $str('Statut.', AssetMetadata::STATUSES),
                    'module' => $str('Libellé du module.'), 'q' => $str('Texte cherché dans le titre, l\'identifiant ou l\'écran.'),
                ]],
                'annotations' => $read,
            ],
            [
                'name' => 'get_mockup',
                'title' => 'Voir une maquette',
                'description' => 'Une maquette : métadonnées, versions précédentes, annotations ; avec include_image, l\'image elle-même (PNG, JPEG, WebP de 8 Mio au plus).',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'id' => $str('Identifiant de la maquette.'),
                    'include_image' => ['type' => 'boolean', 'description' => 'Joindre l\'image (défaut : false).'],
                ], 'required' => ['id']],
                'annotations' => $read,
            ],
            [
                'name' => 'list_annotations',
                'title' => 'Lister les annotations',
                'description' => 'Retours de l\'intégration Dash4 sur les maquettes : implemented (intégré), deviation (Dash4 diffère), missing-data (donnée absente de Dash4), request (maquette à créer ou modifier).',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'asset_id' => $str('Maquette visée.'), 'kind' => $str('Type.', Annotations::KINDS),
                    'status' => $str('Statut (défaut : toutes).', Annotations::STATUSES), 'studio' => $str('Studio.'), 'platform' => $str('Plateforme.'),
                ]],
                'annotations' => $read,
            ],
            [
                'name' => 'add_annotation',
                'title' => 'Ajouter une annotation',
                'description' => 'Ajoute une annotation publique sur une maquette (asset_id) ou un ensemble (scope). Aucune donnée client.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'asset_id' => $str('Maquette visée (ou scope).'),
                    'scope' => ['type' => 'object', 'description' => 'Périmètre si pas de maquette précise.', 'properties' => [
                        'studio' => $str('Studio.'), 'platform' => $str('Plateforme.'), 'screen' => $str('Écran.'), 'theme' => $str('Thème.'),
                    ]],
                    'kind' => $str('Type.', Annotations::KINDS),
                    'title' => $str('Titre, 160 caractères au plus.'),
                    'body' => $str('Détail, 4 000 caractères au plus.'),
                ], 'required' => ['kind', 'title']],
                'annotations' => $write,
            ],
            [
                'name' => 'update_annotation',
                'title' => 'Régler une annotation',
                'description' => 'Change le statut d\'une annotation (open, resolved, wont-fix), avec une réponse et la version de maquette qui la règle.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'id' => $str('Identifiant (ann-0001…).'), 'status' => $str('Statut.', Annotations::STATUSES),
                    'resolution' => $str('Réponse, 2 000 caractères au plus.'), 'resolved_in_version' => ['type' => 'integer', 'minimum' => 1],
                ], 'required' => ['id']],
                'annotations' => $write,
            ],
            [
                'name' => 'upload_mockup',
                'title' => 'Envoyer une maquette',
                'description' => 'Publie une maquette dans le Brand Hub (un commit GitHub, site Netlify public). Fichier en content_base64 (Base64 standard, sans préfixe data:) ou file_url (adresse HTTPS d\'un hôte autorisé). Faire d\'abord dry_run=true.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'metadata' => $metadata,
                    'filename' => $str('Nom du fichier avec extension (.png, .jpg, .webp, .svg, .pdf).'),
                    'content_base64' => $str('Contenu du fichier en Base64 standard.'),
                    'file_url' => $str('Adresse HTTPS du fichier (hôtes autorisés par le serveur).'),
                    'dry_run' => ['type' => 'boolean', 'description' => 'Contrôler sans publier (défaut : true).'],
                ], 'required' => ['metadata', 'filename']],
                'annotations' => $write,
            ],
            [
                'name' => 'get_publication',
                'title' => 'Suivre une publication',
                'description' => 'État d\'un envoi : queued, validating, publishing, published, dry_run_complete, failed ; déploiement pending, ready, failed, unknown.',
                'inputSchema' => ['type' => 'object', 'properties' => ['job_id' => $str('Identifiant renvoyé par upload_mockup.')], 'required' => ['job_id']],
                'annotations' => $read,
            ],
        ];
    }

    /** Exécute un outil ; une erreur métier remonte en BrandHubException (résultat isError). */
    public function call(string $name, array $args, ?BrandHubToken $token): array
    {
        $write = in_array($name, ['add_annotation', 'update_annotation', 'upload_mockup'], true);
        if ($token === null && $write) {
            throw new BrandHubException(401, 'UNAUTHENTICATED', 'Écriture refusée : se connecter avec la clé (adresse secrète ou jeton).');
        }
        $token ??= BrandHubToken::openAccess(); // lecture libre (BRAND_HUB_ACCESS=read)
        if ($write && RateLimiter::tooManyAttempts($key = 'brand-hub:'.$token->id, (int) config('brandhub.limits.requests_per_minute'))) {
            throw new BrandHubException(429, 'RATE_LIMITED', 'Trop d\'écritures : réessayer dans '.RateLimiter::availableIn($key).' s.');
        }
        if ($write) {
            RateLimiter::hit($key, 60);
        }

        return match ($name) {
            'list_mockups' => self::result($this->json($this->library->index($this->request('GET', $token, query: $args)))),
            'get_mockup' => $this->getMockup($args, $token),
            'list_annotations' => self::result($this->json($this->library->annotations($this->request('GET', $token, query: $args)))),
            'add_annotation' => self::result($this->json($this->library->store($this->request('POST', $token, json: $args, key: $this->key($name, $args))))),
            'update_annotation' => $this->updateAnnotation($args, $token),
            'upload_mockup' => $this->upload($args, $token),
            'get_publication' => $this->publication($args, $token),
            default => throw new McpError(-32602, "Outil inconnu : $name."),
        };
    }

    private function getMockup(array $args, BrandHubToken $token): array
    {
        $id = (string) ($args['id'] ?? '');
        $data = $this->json($this->library->show($id));
        $content = [['type' => 'text', 'text' => self::text($data)]];
        if (($args['include_image'] ?? false) === true && ! empty($data['url']) && in_array($data['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) {
            try {
                $image = Http::timeout(30)->get($data['url']);
                if ($image->successful() && strlen($image->body()) <= self::IMAGE_MAX) {
                    $content[] = ['type' => 'image', 'data' => base64_encode($image->body()), 'mimeType' => $data['mime']];
                }
            } catch (ConnectionException) {
                // l'image reste accessible par son adresse
            }
        }

        return ['content' => $content, 'structuredContent' => $data, 'isError' => false];
    }

    private function updateAnnotation(array $args, BrandHubToken $token): array
    {
        $id = (string) ($args['id'] ?? '');
        unset($args['id']);

        return self::result($this->json($this->library->update($this->request('PATCH', $token, json: $args), $id)));
    }

    private function upload(array $args, BrandHubToken $token): array
    {
        $body = [
            'metadata' => $args['metadata'] ?? null,
            'filename' => $args['filename'] ?? null,
            'dry_run' => ($args['dry_run'] ?? true) === true,
        ];
        if (isset($args['file_url'])) {
            [$bytes, $mime] = $this->fetchAllowed((string) $args['file_url']);
            $body['content_base64'] = base64_encode($bytes);
            $body['mime_type'] = $mime;
        } else {
            $body['content_base64'] = $args['content_base64'] ?? null;
            $body['mime_type'] = $this->mimeFromName((string) ($args['filename'] ?? ''));
        }

        $key = $this->key('upload_mockup', [$body['metadata'], $body['filename'], hash('sha256', (string) $body['content_base64']), $body['dry_run']]);
        $accepted = $this->json($this->uploads->storeAsset($this->request('POST', $token, json: $body, key: $key)));
        // Traitement tout de suite pour rendre le résultat dans la même réponse (sans effet s'il est déjà fait)
        $this->publisher->process($accepted['job_id']);

        return $this->publication(['job_id' => $accepted['job_id']], $token);
    }

    private function publication(array $args, BrandHubToken $token): array
    {
        $request = $this->request('GET', $token);

        return self::result($this->json($this->uploads->showJob($request, (string) ($args['job_id'] ?? ''), $this->publisher, $this->deployments)));
    }

    /** Téléchargement d'un fichier depuis un hôte autorisé (HTTPS, sans redirection, taille bornée). */
    private function fetchAllowed(string $url): array
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowed = array_filter(array_map('trim', explode(',', (string) config('brandhub.fetch_hosts'))));
        $ok = ($parts['scheme'] ?? '') === 'https' && $host !== '' && ! isset($parts['user']) && ! isset($parts['port'])
            && collect($allowed)->contains(fn ($h) => $host === $h || str_ends_with($host, '.'.$h));
        if (! $ok) {
            throw BrandHubException::invalid('URL_NOT_ALLOWED', 'Adresse refusée : HTTPS sur un hôte autorisé seulement ('.implode(', ', $allowed ?: ['aucun']).').');
        }
        try {
            $response = Http::withOptions(['allow_redirects' => false, 'stream' => false])->timeout(60)->get($url);
        } catch (ConnectionException) {
            throw BrandHubException::invalid('URL_UNREACHABLE', 'Fichier injoignable à cette adresse.');
        }
        if (! $response->successful()) {
            throw BrandHubException::invalid('URL_UNREACHABLE', "Fichier injoignable (HTTP {$response->status()}).");
        }
        $bytes = $response->body();
        if (strlen($bytes) > (int) config('brandhub.limits.image_bytes')) {
            throw BrandHubException::tooLarge('Fichier trop volumineux.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'bhf');
        file_put_contents($tmp, $bytes);
        $mime = FileInspector::detect($tmp);
        @unlink($tmp);

        return [$bytes, $mime];
    }

    private function mimeFromName(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }

    /** Requête interne vers un contrôleur, avec le jeton déjà authentifié. */
    private function request(string $method, BrandHubToken $token, array $query = [], ?array $json = null, ?string $key = null): Request
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        if ($key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $query = array_filter($query, fn ($v) => is_string($v) && $v !== '');
        $request = Request::create('/api/v1/brand-hub/mcp', $method, $query, [], [], $server, $json !== null ? json_encode($json) : null);
        $request->attributes->set('brand_hub_token', $token);

        return $request;
    }

    /** Clé d'idempotence déterministe : rappeler un outil avec les mêmes arguments ne crée pas de doublon. */
    private function key(string $tool, mixed $args): string
    {
        return 'mcp-'.$tool.'-'.substr(hash('sha256', json_encode($args)), 0, 40);
    }

    private function json(JsonResponse $response): array
    {
        return (array) $response->getData(true);
    }

    public static function result(array $data): array
    {
        return ['content' => [['type' => 'text', 'text' => self::text($data)]], 'structuredContent' => $data, 'isError' => false];
    }

    public static function errorResult(BrandHubException $e): array
    {
        return ['content' => [['type' => 'text', 'text' => self::text(['error' => $e->toError(), 'http_status' => $e->status])]], 'isError' => true];
    }

    private static function text(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
