<?php

namespace App\Http\Controllers\Api\V1\BrandHub;

use App\Http\Controllers\Controller;
use App\Models\BrandHubToken;
use App\Support\BrandHub\Annotations;
use App\Support\BrandHub\BrandHubException;
use App\Support\BrandHub\GitHubRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Lecture du Brand Hub (maquettes publiées, avec leurs annotations) et annotations des maquettes :
 * retour de l'intégration Dash4 vers la conception, pour que les maquettes restent à jour.
 */
class BrandHubLibraryController extends Controller
{
    private const CACHE_KEY = 'brand-hub:library';

    /** GET /assets — catalogue publié, filtrable (studio, platform, theme, status, module, q). */
    public function index(Request $request): JsonResponse
    {
        $library = $this->library();
        $assets = array_values(array_filter($library['catalogue'], function (array $entry) use ($request) {
            foreach (['studio', 'platform', 'theme', 'status', 'module'] as $f) {
                if ($request->filled($f) && (string) ($entry[$f] ?? '') !== $request->query($f)) {
                    return false;
                }
            }
            $q = mb_strtolower((string) $request->query('q', ''));

            return $q === '' || str_contains(mb_strtolower(($entry['title'] ?? '').' '.($entry['id'] ?? '').' '.($entry['screen'] ?? '')), $q);
        }));

        return response()->json([
            'commit' => $library['head'],
            'count' => count($assets),
            'assets' => array_map(fn ($e) => $this->present($e, $library['annotations']), $assets),
        ]);
    }

    /** GET /assets/{id} — une maquette, ses versions précédentes et toutes ses annotations. */
    public function show(string $id): JsonResponse
    {
        $library = $this->library();
        foreach ($library['catalogue'] as $entry) {
            if ((string) ($entry['id'] ?? '') === $id) {
                return response()->json($this->present($entry, $library['annotations'], full: true) + ['commit' => $library['head']]);
            }
        }
        throw new BrandHubException(404, 'ASSET_NOT_FOUND', 'Maquette introuvable dans le catalogue publié.');
    }

    /** GET /annotations — filtres asset_id, kind, status, studio, platform. */
    public function annotations(Request $request): JsonResponse
    {
        $library = $this->library();
        $list = Annotations::filter($library['annotations'], array_filter($request->only(['asset_id', 'kind', 'status', 'studio', 'platform']), 'is_string'));

        return response()->json(['commit' => $library['head'], 'count' => count($list), 'annotations' => $list]);
    }

    /** POST /annotations — ajoute une annotation (commit sur public/annotations.json). */
    public function store(Request $request): JsonResponse
    {
        $token = $this->writer($request);
        $key = $this->idempotencyKey($request);
        $data = Annotations::validate($request->json()->all());
        $cacheKey = 'brand-hub:annotation:'.$token->id.':'.hash('sha256', $key);
        $hash = hash('sha256', json_encode($data));
        if ($previous = Cache::get($cacheKey)) {
            if ($previous['hash'] !== $hash) {
                throw BrandHubException::conflict('IDEMPOTENCY_CONFLICT', 'Cette clé d\'idempotence a déjà servi pour une autre annotation.');
            }

            return response()->json($previous['body'], 201);
        }

        $data['author'] ??= $token->name;
        $out = GitHubRepository::fromConfig()->updateFiles(function (array $snapshot) use ($data) {
            $list = GitHubRepository::fromConfig()->readList($snapshot['tree'], Annotations::PATH);
            $annotation = ['id' => Annotations::nextId($list)] + $data + ['created_at' => now()->toIso8601String()];
            $list[] = $annotation;

            return [[Annotations::PATH => Annotations::encode($list)], $annotation];
        }, 'Brand Hub : annotation');

        Cache::forget(self::CACHE_KEY);
        $body = ['annotation' => $out['result'], 'commit_sha' => $out['commit']];
        Cache::put($cacheKey, ['hash' => $hash, 'body' => $body], now()->addDay());

        return response()->json($body, 201);
    }

    /** PATCH /annotations/{id} — statut (open, resolved, wont-fix), réponse, version de maquette qui la règle. */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->writer($request);
        $input = $request->json()->all();
        $errors = [];
        if (array_diff(array_keys($input), ['status', 'resolution', 'resolved_in_version'])) {
            $errors[] = ['field' => 'body', 'message' => 'Champs modifiables : status, resolution, resolved_in_version.'];
        }
        if (isset($input['status']) && ! in_array($input['status'], Annotations::STATUSES, true)) {
            $errors[] = ['field' => 'status', 'message' => 'Valeur attendue : '.implode(', ', Annotations::STATUSES).'.'];
        }
        if (isset($input['resolution']) && (! is_string($input['resolution']) || mb_strlen($input['resolution']) > 2000)) {
            $errors[] = ['field' => 'resolution', 'message' => 'Texte de 2 000 caractères au plus.'];
        }
        if (isset($input['resolved_in_version']) && (! is_int($input['resolved_in_version']) || $input['resolved_in_version'] < 1)) {
            $errors[] = ['field' => 'resolved_in_version', 'message' => 'Entier positif.'];
        }
        if ($errors || $input === []) {
            throw BrandHubException::invalid('INVALID_ANNOTATION', 'Modification invalide.', $errors);
        }

        $out = GitHubRepository::fromConfig()->updateFiles(function (array $snapshot) use ($id, $input) {
            $list = GitHubRepository::fromConfig()->readList($snapshot['tree'], Annotations::PATH);
            foreach ($list as $i => $a) {
                if (($a['id'] ?? null) === $id) {
                    $a = array_merge($a, $input, ['updated_at' => now()->toIso8601String()]);
                    if (in_array($a['status'], ['resolved', 'wont-fix'], true)) {
                        $a['resolved_at'] ??= now()->toIso8601String();
                    } else {
                        unset($a['resolved_at']);
                    }
                    $list[$i] = $a;

                    return [[Annotations::PATH => Annotations::encode($list)], $a];
                }
            }
            throw new BrandHubException(404, 'ANNOTATION_NOT_FOUND', 'Annotation introuvable.');
        }, "Brand Hub : annotation $id");

        Cache::forget(self::CACHE_KEY);

        return response()->json(['annotation' => $out['result'], 'commit_sha' => $out['commit']]);
    }

    // ---------------------------------------------------------------------------------------------

    /** Catalogue et annotations de la tête de branche, gardés 30 secondes. */
    private function library(): array
    {
        return Cache::remember(self::CACHE_KEY, 30, function () {
            $github = GitHubRepository::fromConfig();
            $snapshot = $github->snapshot();

            return [
                'head' => $snapshot['head'],
                'catalogue' => $snapshot['catalogue'],
                'annotations' => $github->readList($snapshot['tree'], Annotations::PATH),
            ];
        });
    }

    private function present(array $entry, array $annotations, bool $full = false): array
    {
        $base = (string) config('brandhub.public_url');
        $mine = Annotations::filter($annotations, ['asset_id' => (string) ($entry['id'] ?? '')]);
        $entry['url'] = isset($entry['path']) ? $base.'/'.$entry['path'] : null;
        $entry['annotations_open'] = count(array_filter($mine, fn ($a) => ($a['status'] ?? 'open') === 'open'));
        if ($full) {
            $entry['annotations'] = $mine;
            $entry['previous_versions'] = array_map(fn ($p) => $p + ['url' => isset($p['path']) ? $base.'/'.$p['path'] : null], $entry['previous_versions'] ?? []);
        }

        return $entry;
    }

    private function writer(Request $request): BrandHubToken
    {
        $token = $request->attributes->get('brand_hub_token');
        if (! $token->can_publish) {
            throw new BrandHubException(403, 'FORBIDDEN', 'Ce jeton ne peut pas écrire dans le Brand Hub.');
        }

        return $token;
    }

    private function idempotencyKey(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '' || strlen($key) > 128 || ! preg_match('/^[\x21-\x7E]+$/', $key)) {
            throw BrandHubException::malformed('En-tête Idempotency-Key obligatoire (1 à 128 caractères imprimables, sans espace).');
        }

        return $key;
    }
}
