<?php

namespace App\Http\Controllers\Api\V1\BrandHub;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandHubJobResource;
use App\Jobs\PublishBrandHubJob;
use App\Models\BrandHubJob;
use App\Models\BrandHubToken;
use App\Support\BrandHub\AssetMetadata;
use App\Support\BrandHub\BatchReader;
use App\Support\BrandHub\BrandHubException;
use App\Support\BrandHub\DeploymentChecker;
use App\Support\BrandHub\FileInspector;
use App\Support\BrandHub\GitHubRepository;
use App\Support\BrandHub\Planner;
use App\Support\BrandHub\Publisher;
use App\Support\BrandHub\ZipInspector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * TYTO Brand Hub — Upload API v1 : réception des maquettes Web et Mobile (une à une ou en ZIP),
 * contrôle, puis publication dans le dépôt GitHub du Brand Hub (docs/BRAND_HUB_UPLOAD_API.md).
 */
class BrandHubController extends Controller
{
    /** GET /health — disponibilité, version, formats et limites effectives ; aucun secret. */
    public function health(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'service' => 'tyto-brand-hub-upload',
            'api_version' => 'v1',
            'version' => config('brandhub.version'),
            'time' => now()->toIso8601String(),
            'publishing' => [
                'configured' => GitHubRepository::configured(),
                'repository' => config('brandhub.github.repository'),
                'branch' => config('brandhub.github.branch'),
                'public_url' => config('brandhub.public_url'),
                'deployment_tracking' => filled(config('brandhub.netlify.token')) ? 'netlify' : 'public-files',
            ],
            'authentication' => match (config('brandhub.access')) {
                'open' => 'aucune (accès libre de développement) ; un jeton Bearer reste accepté',
                'read' => 'lectures libres ; envois et annotations : Authorization: Bearer <jeton d\'envoi>',
                default => 'Authorization: Bearer <jeton d\'envoi>',
            },
            'access' => config('brandhub.access'),
            'shared_key' => strlen((string) config('brandhub.shared_key')) >= 24,
            'formats' => [
                'assets' => array_keys(FileInspector::TYPES),
                'asset_encodings' => ['multipart/form-data', 'application/json (content_base64)'],
                'batches' => BatchReader::FORMATS,
                'platforms' => AssetMetadata::PLATFORMS,
                'themes' => AssetMetadata::THEMES,
                'statuses' => AssetMetadata::STATUSES,
            ],
            'limits' => self::limits(),
        ]);
    }

    /** Limites du contrat, bornées par la configuration PHP réelle du serveur. */
    public static function limits(): array
    {
        $l = config('brandhub.limits');
        $php = min(self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size'));

        return [
            'image_bytes' => min($l['image_bytes'], $php),
            'zip_bytes' => min($l['zip_bytes'], $php),
            'unzipped_bytes' => $l['unzipped_bytes'],
            'zip_entries' => $l['zip_entries'],
            'requests_per_minute' => $l['requests_per_minute'],
            'json_base64_bytes' => min($l['image_bytes'], (int) floor(self::iniBytes('post_max_size') * 3 / 4)),
        ];
    }

    private static function iniBytes(string $key): int
    {
        $v = trim((string) ini_get($key));
        if ($v === '' || $v === '0' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $v;

        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /** POST /assets — une maquette (multipart, ou JSON avec content_base64). */
    public function storeAsset(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $key = $this->idempotencyKey($request);
        $jobId = BrandHubJob::newId();
        $dir = config('brandhub.work_dir').'/'.$jobId;
        File::ensureDirectoryExists($dir, 0700);

        try {
            [$path, $filename, $declared, $rawMeta] = $request->isJson()
                ? $this->readJsonAsset($request, $dir)
                : $this->readMultipartAsset($request, $dir);
            $dryRun = $this->bool($request->input('dry_run'), false);

            $hash = $this->requestHash('asset', [$rawMeta, hash_file('sha256', $path), $dryRun]);
            if ($existing = $this->replay($token, $key, $hash)) {
                File::deleteDirectory($dir);

                return $existing;
            }
            $this->authorizePublish($token, $dryRun);

            $meta = AssetMetadata::validate($rawMeta);
            $file = FileInspector::inspect($path, $filename, $declared, self::limits()['image_bytes']);
            BatchReader::checkSha($meta, $file, $filename ?? $meta['id']);
            $final = $dir.'/'.$meta['id'].'.'.$file['ext'];
            rename($path, $final);
            $item = Planner::versionedItem($meta, $file, $final, $filename);

            return $this->queue($request, $token, $jobId, $key, $hash, 'asset', null, $dryRun, [$item]);
        } catch (Throwable $e) {
            File::deleteDirectory($dir);
            throw $e;
        }
    }

    /** POST /batches — archive ZIP (tyto-public-v1 ou manifest-v1), dry run par défaut. */
    public function storeBatch(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $key = $this->idempotencyKey($request);

        $upload = $request->file('file');
        if (! $upload instanceof UploadedFile) {
            throw BrandHubException::malformed('Champ « file » (archive ZIP) manquant.');
        }
        $this->assertUploaded($upload);
        $format = $request->input('format');
        if (! is_string($format) || $format === '') {
            throw BrandHubException::malformed('Champ « format » manquant : tyto-public-v1 ou manifest-v1.');
        }
        if (! in_array($format, BatchReader::FORMATS, true)) {
            throw BrandHubException::invalid('INVALID_FORMAT', 'Format inconnu : tyto-public-v1 ou manifest-v1.');
        }
        $dryRun = $this->bool($request->input('dry_run'), true);
        $limits = self::limits();
        if ($upload->getSize() > $limits['zip_bytes']) {
            throw BrandHubException::tooLarge(sprintf('Archive trop volumineuse (maximum %s).', FileInspector::human($limits['zip_bytes'])));
        }

        $hash = $this->requestHash('batch', [$format, hash_file('sha256', $upload->getRealPath()), $dryRun]);
        if ($existing = $this->replay($token, $key, $hash)) {
            return $existing;
        }
        $this->authorizePublish($token, $dryRun);

        $jobId = BrandHubJob::newId();
        $dir = config('brandhub.work_dir').'/'.$jobId;
        File::ensureDirectoryExists($dir.'/files', 0700);
        try {
            $files = ZipInspector::extract($upload->getRealPath(), $dir.'/files', $limits['zip_entries'], $limits['unzipped_bytes'], $limits['image_bytes']);
            $items = BatchReader::read($format, $files, $limits['image_bytes']);

            return $this->queue($request, $token, $jobId, $key, $hash, 'batch', $format, $dryRun, $items);
        } catch (Throwable $e) {
            File::deleteDirectory($dir);
            throw $e;
        }
    }

    /** GET /jobs/{job} — état et résultat ; seulement pour le jeton qui a créé le travail. */
    public function showJob(Request $request, string $job, Publisher $publisher, DeploymentChecker $deployments): JsonResponse
    {
        $token = $this->token($request);
        $model = BrandHubJob::query()->whereKey($job)->where('brand_hub_token_id', $token->id)->first();
        if (! $model) {
            throw new BrandHubException(404, 'JOB_NOT_FOUND', 'Travail introuvable.');
        }

        // Publication jamais lancée après la réponse (processus interrompu) : on la fait maintenant
        if ($model->status === 'queued' && $model->created_at->diffInSeconds(now()) > 60) {
            $publisher->process($model->id);
            $model->refresh();
        }
        $deployments->refresh($model);

        $response = (new BrandHubJobResource($model->refresh()))->response();
        if (in_array($model->status, ['queued', 'validating', 'publishing'], true) || $model->deployment_status === 'pending') {
            $response->header('Retry-After', '5');
        }

        return $response;
    }

    // --- Lecture des envois -------------------------------------------------------------------

    private function readMultipartAsset(Request $request, string $dir): array
    {
        $upload = $request->file('file');
        if (! $upload instanceof UploadedFile) {
            throw BrandHubException::malformed('Champ « file » manquant.');
        }
        $this->assertUploaded($upload);
        $raw = $request->input('metadata');
        if (! is_string($raw) || $raw === '') {
            throw BrandHubException::malformed('Champ « metadata » (chaîne JSON) manquant.');
        }
        $meta = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw BrandHubException::malformed('« metadata » n\'est pas un JSON valide : '.json_last_error_msg().'.');
        }
        if ($upload->getSize() > self::limits()['image_bytes']) {
            throw BrandHubException::tooLarge(sprintf('Fichier trop volumineux (maximum %s).', FileInspector::human(self::limits()['image_bytes'])));
        }
        $path = $dir.'/upload';
        copy($upload->getRealPath(), $path);

        return [$path, $upload->getClientOriginalName() ?: null, $upload->getClientMimeType(), $meta];
    }

    private function readJsonAsset(Request $request, string $dir): array
    {
        $body = $request->json()->all();
        $meta = $body['metadata'] ?? null;
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        $content = $body['content_base64'] ?? null;
        $filename = $body['filename'] ?? null;
        $mime = $body['mime_type'] ?? null;
        if (! is_array($meta) || ! is_string($content) || $content === '' || ! is_string($filename) || ! is_string($mime)) {
            throw BrandHubException::malformed('Champs attendus : metadata, filename, mime_type, content_base64.');
        }
        $limit = self::limits()['image_bytes'];
        if (strlen($content) > (int) ceil($limit * 4 / 3) + 4) {
            throw BrandHubException::tooLarge(sprintf('Fichier trop volumineux (maximum %s).', FileInspector::human($limit)));
        }
        if (str_starts_with($content, 'data:')) {
            throw BrandHubException::malformed('content_base64 doit être en Base64 standard, sans préfixe data URI.');
        }
        $bytes = base64_decode($content, true);
        if ($bytes === false) {
            throw BrandHubException::malformed('content_base64 n\'est pas du Base64 valide.');
        }
        $path = $dir.'/upload';
        file_put_contents($path, $bytes);

        return [$path, basename(str_replace('\\', '/', $filename)), $mime, $meta];
    }

    // --- Outils ----------------------------------------------------------------------------------

    private function token(Request $request): BrandHubToken
    {
        return $request->attributes->get('brand_hub_token');
    }

    private function idempotencyKey(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '' || strlen($key) > 128 || ! preg_match('/^[\x21-\x7E]+$/', $key)) {
            throw BrandHubException::malformed('En-tête Idempotency-Key obligatoire (1 à 128 caractères imprimables, sans espace).');
        }

        return $key;
    }

    private function assertUploaded(UploadedFile $upload): void
    {
        if (in_array($upload->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw BrandHubException::tooLarge('Fichier trop volumineux pour le serveur.');
        }
        if (! $upload->isValid()) {
            throw BrandHubException::malformed('Fichier mal reçu : '.$upload->getErrorMessage());
        }
    }

    private function bool(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        return match (strtolower((string) $value)) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw BrandHubException::invalid('INVALID_DRY_RUN', '« dry_run » doit valoir true ou false.'),
        };
    }

    private function requestHash(string $kind, array $parts): string
    {
        $normalize = function ($v) use (&$normalize) {
            if (is_array($v)) {
                if (! array_is_list($v)) {
                    ksort($v);
                }

                return array_map($normalize, $v);
            }

            return $v;
        };

        return hash('sha256', json_encode([$kind, $normalize($parts)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Même clé : même contenu → même résultat ; contenu différent → 409. */
    private function replay(BrandHubToken $token, string $key, string $hash): ?JsonResponse
    {
        $job = BrandHubJob::query()->where('brand_hub_token_id', $token->id)->where('idempotency_key', $key)->first();
        if (! $job) {
            return null;
        }
        if ($job->request_hash !== $hash) {
            throw BrandHubException::conflict('IDEMPOTENCY_CONFLICT', 'Cette clé d\'idempotence a déjà servi pour un autre contenu.');
        }

        return $this->accepted($job);
    }

    private function authorizePublish(BrandHubToken $token, bool $dryRun): void
    {
        if (! GitHubRepository::configured()) {
            throw new BrandHubException(503, 'PUBLISHING_NOT_CONFIGURED', 'Service indisponible : le dépôt GitHub du Brand Hub n\'est pas configuré sur le serveur.');
        }
        if (! $dryRun && ! $token->can_publish) {
            throw new BrandHubException(403, 'FORBIDDEN', 'Ce jeton ne peut faire que des contrôles (dry run), pas publier.');
        }
    }

    private function queue(Request $request, BrandHubToken $token, string $jobId, string $key, string $hash, string $kind, ?string $format, bool $dryRun, array $items): JsonResponse
    {
        try {
            $job = BrandHubJob::create([
                'id' => $jobId,
                'brand_hub_token_id' => $token->id,
                'idempotency_key' => $key,
                'request_hash' => $hash,
                'kind' => $kind,
                'format' => $format,
                'dry_run' => $dryRun,
                'status' => 'queued',
                'payload' => ['items' => $items, 'request_id' => $request->header('X-Request-Id') ?: (string) Str::uuid()],
            ]);
        } catch (UniqueConstraintViolationException) {
            // Deux envois simultanés avec la même clé : on renvoie le travail déjà créé
            File::deleteDirectory(config('brandhub.work_dir').'/'.$jobId);

            return $this->replay($token, $key, $hash) ?? throw BrandHubException::conflict('IDEMPOTENCY_CONFLICT', 'Envoi concurrent avec la même clé.');
        }

        PublishBrandHubJob::dispatchAfterResponse($job->id);

        return $this->accepted($job);
    }

    private function accepted(BrandHubJob $job): JsonResponse
    {
        $url = '/api/v1/brand-hub/jobs/'.$job->id;

        return response()->json(['job_id' => $job->id, 'status' => $job->status, 'status_url' => $url], 202)
            ->header('Location', $url);
    }
}
