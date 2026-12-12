<?php

use App\Models\BrandHubJob;
use App\Models\BrandHubToken;
use App\Support\BrandHub\GitBlob;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/*
| TYTO Brand Hub — Upload API v1. GitHub est simulé en mémoire (API Git Data) et le site Netlify
| sert les fichiers du dernier commit : on vérifie les octets publiés, le catalogue et l'unicité du commit.
*/

/** Faux dépôt GitHub : fichiers par commit, blobs, arbres, avance non forcée de la branche. */
function fakeBrandHubGitHub(array $files = ['public/catalogue.json' => "[]\n", 'src/App.vue' => '<template/>'], int $rejectMoves = 0): ArrayObject
{
    $repo = new ArrayObject([
        'head' => 'c0',
        'commits' => ['c0' => ['tree' => 't0', 'parent' => null]],
        'trees' => ['t0' => $files],
        'blobs' => [],
        'reject_moves' => $rejectMoves,
        'blob_posts' => 0,
    ]);
    foreach ($files as $content) {
        $repo['blobs'][GitBlob::sha($content)] = $content;
    }

    Http::fake(function (HttpRequest $request) use ($repo) {
        $url = $request->url();
        $path = parse_url($url, PHP_URL_PATH);

        if (str_starts_with($url, 'https://tytobrand.netlify.app/')) {
            $file = 'public'.$path;
            $content = $repo['trees'][$repo['commits'][$repo['head']]['tree']][$file] ?? null;

            return $content === null ? Http::response('', 404) : Http::response($content, 200);
        }

        $git = preg_replace('#^/repos/desmond8500/tytobrandhub/#', '', $path);
        $method = $request->method();

        if ($method === 'GET' && $git === 'git/ref/heads/main') {
            return Http::response(['object' => ['sha' => $repo['head']]]);
        }
        if ($method === 'GET' && preg_match('#^git/commits/(.+)$#', $git, $m)) {
            return Http::response(['sha' => $m[1], 'tree' => ['sha' => $repo['commits'][$m[1]]['tree']]]);
        }
        if ($method === 'GET' && preg_match('#^git/trees/(.+)$#', $git, $m)) {
            $nodes = [];
            foreach ($repo['trees'][$m[1]] as $p => $content) {
                $nodes[] = ['path' => $p, 'type' => 'blob', 'mode' => '100644', 'sha' => GitBlob::sha($content)];
            }

            return Http::response(['sha' => $m[1], 'tree' => $nodes, 'truncated' => false]);
        }
        if ($method === 'GET' && preg_match('#^git/blobs/(.+)$#', $git, $m)) {
            return Http::response(['content' => base64_encode($repo['blobs'][$m[1]]), 'encoding' => 'base64']);
        }
        if ($method === 'POST' && $git === 'git/blobs') {
            $content = base64_decode($request['content'], true);
            $sha = GitBlob::sha($content);
            $blobs = $repo['blobs'];
            $blobs[$sha] = $content;
            $repo['blobs'] = $blobs;
            $repo['blob_posts']++;

            return Http::response(['sha' => $sha], 201);
        }
        if ($method === 'POST' && $git === 'git/trees') {
            $files = $repo['trees'][$request['base_tree']];
            foreach ($request['tree'] as $entry) {
                $files[$entry['path']] = $repo['blobs'][$entry['sha']];
            }
            $sha = 't'.count($repo['trees']);
            $trees = $repo['trees'];
            $trees[$sha] = $files;
            $repo['trees'] = $trees;

            return Http::response(['sha' => $sha], 201);
        }
        if ($method === 'POST' && $git === 'git/commits') {
            $sha = 'c'.count($repo['commits']);
            $commits = $repo['commits'];
            $commits[$sha] = ['tree' => $request['tree'], 'parent' => $request['parents'][0], 'message' => $request['message']];
            $repo['commits'] = $commits;

            return Http::response(['sha' => $sha], 201);
        }
        if ($method === 'PATCH' && $git === 'git/refs/heads/main') {
            expect($request['force'])->toBeFalse();
            if ($repo['reject_moves'] > 0) {
                // Quelqu'un publie entre-temps : nouveau commit sur la branche
                $repo['reject_moves']--;
                $tree = $repo['trees'][$repo['commits'][$repo['head']]['tree']];
                $tree['README.md'] = 'modifié ailleurs';
                $trees = $repo['trees'];
                $trees['tx'.$repo['reject_moves']] = $tree;
                $repo['trees'] = $trees;
                $commits = $repo['commits'];
                $commits['cx'.$repo['reject_moves']] = ['tree' => 'tx'.$repo['reject_moves'], 'parent' => $repo['head']];
                $repo['commits'] = $commits;
                $repo['head'] = 'cx'.$repo['reject_moves'];

                return Http::response(['message' => 'Update is not a fast forward'], 422);
            }
            if ($repo['commits'][$request['sha']]['parent'] !== $repo['head']) {
                return Http::response(['message' => 'Update is not a fast forward'], 422);
            }
            $repo['head'] = $request['sha'];

            return Http::response(['object' => ['sha' => $request['sha']]]);
        }
        if ($method === 'GET' && str_starts_with($git, 'compare/')) {
            return Http::response(['status' => 'identical']);
        }

        return Http::response(['message' => "Non simulé : $method $git"], 500);
    });

    return $repo;
}

/** Fichiers de la tête de branche du faux dépôt. */
function brandHubFiles(ArrayObject $repo): array
{
    return $repo['trees'][$repo['commits'][$repo['head']]['tree']];
}

function brandHubMeta(array $overrides = []): array
{
    return array_merge([
        'id' => '032',
        'studio' => 'dashboard',
        'screen' => 'dashboard-overview',
        'platform' => 'web',
        'theme' => 'mineral-light',
        'title' => 'Dashboard Web — Mineral Light',
        'status' => 'reference',
        'version' => 1,
    ], $overrides);
}

function brandHubHeaders(string $token, string $key): array
{
    return ['Authorization' => "Bearer $token", 'Idempotency-Key' => $key, 'Accept' => 'application/json'];
}

function brandHubUpload($test, string $token, string $key, UploadedFile $file, array $meta, array $extra = [])
{
    return $test->post('/api/v1/brand-hub/assets', ['file' => $file, 'metadata' => json_encode($meta)] + $extra, brandHubHeaders($token, $key));
}

function brandHubZip(array $entries): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'bhz').'.zip';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    return new UploadedFile($path, 'pack.zip', 'application/zip', null, true);
}

function brandHubPng(int $w = 40, int $h = 30, int $seed = 0): string
{
    $im = imagecreatetruecolor($w, $h);
    imagesetpixel($im, 0, 0, $seed);
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
}

beforeEach(function () {
    config([
        'brandhub.github.token' => 'github-test-token',
        'brandhub.github.repository' => 'desmond8500/tytobrandhub',
        'brandhub.github.branch' => 'main',
        'brandhub.github.api_url' => 'https://api.github.com',
        'brandhub.public_url' => 'https://tytobrand.netlify.app',
        'brandhub.netlify.token' => null,
        'brandhub.work_dir' => storage_path('framework/testing/brand-hub'),
    ]);
    [, $this->token] = BrandHubToken::issue('ChatGPT');
});

it('expose la santé du service, les formats et les limites, sans secret', function () {
    $response = $this->getJson('/api/v1/brand-hub/health')->assertOk();

    expect($response->json('status'))->toBe('ok')
        ->and($response->json('publishing.configured'))->toBeTrue()
        ->and($response->json('formats.batches'))->toBe(['tyto-public-v1', 'manifest-v1'])
        ->and($response->json('limits.zip_entries'))->toBe(200)
        ->and($response->getContent())->not->toContain('github-test-token');
});

it('refuse un jeton absent, invalide ou révoqué', function () {
    $this->postJson('/api/v1/brand-hub/assets', [], ['Idempotency-Key' => 'k'])
        ->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    $this->postJson('/api/v1/brand-hub/assets', [], ['Authorization' => 'Bearer faux', 'Idempotency-Key' => 'k'])->assertStatus(401);

    BrandHubToken::query()->update(['revoked_at' => now()]);
    $this->postJson('/api/v1/brand-hub/assets', [], ['Authorization' => "Bearer {$this->token}", 'Idempotency-Key' => 'k'])->assertStatus(401);
});

it('exige une clé d\'idempotence', function () {
    $this->post('/api/v1/brand-hub/assets', [], ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
        ->assertStatus(400)->assertJsonPath('error.code', 'MALFORMED_REQUEST');
});

it('publie une maquette originale en un commit : octets identiques, catalogue et URL corrects', function () {
    $repo = fakeBrandHubGitHub();
    $png = brandHubPng();
    $file = UploadedFile::fake()->createWithContent('032.png', $png);

    $response = brandHubUpload($this, $this->token, 'dashboard-032-v1', $file, brandHubMeta());
    $response->assertStatus(202)->assertHeader('Location');
    $jobId = $response->json('job_id');

    $job = $this->getJson("/api/v1/brand-hub/jobs/$jobId", ['Authorization' => "Bearer {$this->token}"])->assertOk();
    expect($job->json('status'))->toBe('published')
        ->and($job->json('github.commit_sha'))->toBe('c1')
        ->and($job->json('assets.0.path'))->toBe('public/assets/dashboard/web/mineral-light/032-v1.png')
        ->and($job->json('assets.0.url'))->toBe('https://tytobrand.netlify.app/assets/dashboard/web/mineral-light/032-v1.png')
        ->and($job->json('assets.0.sha256'))->toBe(hash('sha256', $png))
        ->and($job->json('deployment.status'))->toBe('ready'); // le faux site sert déjà le commit

    $files = brandHubFiles($repo);
    expect($files['public/assets/dashboard/web/mineral-light/032-v1.png'])->toBe($png)
        ->and($files['src/App.vue'])->toBe('<template/>')
        ->and(count($repo['commits']))->toBe(2);

    $catalogue = json_decode($files['public/catalogue.json'], true);
    expect($catalogue)->toHaveCount(1)
        ->and($catalogue[0])->toMatchArray([
            'id' => '032', 'module' => 'Dashboard', 'theme' => 'mineral-light', 'title' => 'Dashboard Web — Mineral Light',
            'source' => '032.png', 'path' => 'assets/dashboard/web/mineral-light/032-v1.png', 'status' => 'reference', 'version' => 1,
        ]);
});

it('rejoue la même clé sans doublon et refuse la même clé pour un autre contenu', function () {
    $repo = fakeBrandHubGitHub();
    $png = brandHubPng();

    $first = brandHubUpload($this, $this->token, 'cle-1', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta());
    $again = brandHubUpload($this, $this->token, 'cle-1', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta());
    expect($again->json('job_id'))->toBe($first->json('job_id'))
        ->and(BrandHubJob::count())->toBe(1)
        ->and(count($repo['commits']))->toBe(2);

    brandHubUpload($this, $this->token, 'cle-1', UploadedFile::fake()->createWithContent('032.png', brandHubPng(seed: 9)), brandHubMeta())
        ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
});

it('ne crée pas de doublon pour un fichier déjà publié et refuse un contenu différent sous la même version', function () {
    $repo = fakeBrandHubGitHub();
    $png = brandHubPng();
    brandHubUpload($this, $this->token, 'a', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta());

    $same = brandHubUpload($this, $this->token, 'b', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta());
    $job = BrandHubJob::find($same->json('job_id'));
    expect($job->status)->toBe('published')
        ->and($job->result['assets'][0]['action'])->toBe('unchanged')
        ->and(count($repo['commits']))->toBe(2);

    $other = brandHubUpload($this, $this->token, 'c', UploadedFile::fake()->createWithContent('032.png', brandHubPng(seed: 5)), brandHubMeta());
    $job = BrandHubJob::find($other->json('job_id'));
    expect($job->status)->toBe('failed')
        ->and($job->errors[0]['code'])->toBe('COLLISION')
        ->and($job->errors[0]['details'][0]['code'])->toBe('HASH_CONFLICT')
        ->and(count($repo['commits']))->toBe(2);
});

it('publie une nouvelle version en conservant l\'ancien fichier', function () {
    $repo = fakeBrandHubGitHub();
    $v1 = brandHubPng();
    $v2 = brandHubPng(seed: 3);
    brandHubUpload($this, $this->token, 'v1', UploadedFile::fake()->createWithContent('032.png', $v1), brandHubMeta());
    brandHubUpload($this, $this->token, 'v2', UploadedFile::fake()->createWithContent('032.png', $v2), brandHubMeta(['version' => 2, 'status' => 'validated']));

    $files = brandHubFiles($repo);
    $catalogue = json_decode($files['public/catalogue.json'], true);
    expect($files['public/assets/dashboard/web/mineral-light/032-v1.png'])->toBe($v1)
        ->and($files['public/assets/dashboard/web/mineral-light/032-v2.png'])->toBe($v2)
        ->and($catalogue)->toHaveCount(1)
        ->and($catalogue[0]['version'])->toBe(2)
        ->and($catalogue[0]['status'])->toBe('validated')
        ->and($catalogue[0]['previous_versions'][0])->toBe(['version' => 1, 'path' => 'assets/dashboard/web/mineral-light/032-v1.png']);
});

it('refuse un type annoncé incohérent, un fichier trop gros et des métadonnées invalides', function () {
    fakeBrandHubGitHub();
    $png = brandHubPng();

    brandHubUpload($this, $this->token, 'm', UploadedFile::fake()->createWithContent('032.webp', $png), brandHubMeta())
        ->assertStatus(415)->assertJsonPath('error.code', 'MIME_MISMATCH');

    brandHubUpload($this, $this->token, 'x', UploadedFile::fake()->createWithContent('outil.png', "MZ\x90\0exécutable"), brandHubMeta())
        ->assertStatus(415)->assertJsonPath('error.code', 'UNSUPPORTED_TYPE');

    config(['brandhub.limits.image_bytes' => 50]);
    brandHubUpload($this, $this->token, 's', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta())
        ->assertStatus(413)->assertJsonPath('error.code', 'PAYLOAD_TOO_LARGE');
    config(['brandhub.limits.image_bytes' => 20 * 1024 * 1024]);

    $response = brandHubUpload($this, $this->token, 'i', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta(['id' => 32, 'status' => 'validé']));
    $response->assertStatus(422)->assertJsonPath('error.code', 'INVALID_METADATA');
    expect(collect($response->json('error.details'))->pluck('field')->all())->toContain('metadata.id', 'metadata.status');

    brandHubUpload($this, $this->token, 'h', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta(['sha256' => str_repeat('a', 64)]))
        ->assertStatus(422)->assertJsonPath('error.code', 'CHECKSUM_MISMATCH');

    expect(BrandHubJob::count())->toBe(0);
});

it('refuse un SVG actif', function () {
    fakeBrandHubGitHub();
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

    brandHubUpload($this, $this->token, 'svg', UploadedFile::fake()->createWithContent('logo.svg', $svg), brandHubMeta())
        ->assertStatus(415)->assertJsonPath('error.code', 'ACTIVE_SVG');
});

it('accepte l\'envoi en JSON avec content_base64', function () {
    $repo = fakeBrandHubGitHub();
    $png = brandHubPng();

    $response = $this->postJson('/api/v1/brand-hub/assets', [
        'metadata' => brandHubMeta(['id' => '040', 'platform' => 'mobile', 'theme' => 'dark']),
        'filename' => '040.png',
        'mime_type' => 'image/png',
        'content_base64' => base64_encode($png),
    ], brandHubHeaders($this->token, 'json-040'));

    $response->assertStatus(202);
    expect(brandHubFiles($repo)['public/assets/dashboard/mobile/dark/040-v1.png'])->toBe($png);
});

it('contrôle une archive tyto-public-v1 en dry run sans commit, puis la publie en un seul commit', function () {
    $existing = [['id' => '001', 'module' => 'Client', 'theme' => 'Dark', 'title' => 'Client 360', 'path' => 'assets/001.png', 'status' => 'Validé', 'note' => 'à garder']];
    $repo = fakeBrandHubGitHub([
        'public/catalogue.json' => json_encode($existing),
        'public/assets/001.png' => brandHubPng(seed: 1),
    ]);
    $catalogue = [
        ['id' => '032', 'module' => 'Dashboard', 'theme' => 'Mineral Light', 'title' => 'Cockpit', 'source' => '032.png', 'path' => 'assets/032.png', 'status' => 'Référence'],
        ['id' => '012', 'module' => 'Mobile Terrain', 'theme' => 'Dark', 'title' => 'Accueil', 'source' => '012.png', 'path' => 'assets/012.png', 'status' => 'Référence'],
    ];
    $entries = [
        'TYTO_Dashboard/public/catalogue.json' => json_encode($catalogue),
        'TYTO_Dashboard/public/assets/032.png' => brandHubPng(seed: 32),
        'TYTO_Dashboard/public/assets/012.png' => brandHubPng(seed: 12),
    ];

    $dry = $this->post('/api/v1/brand-hub/batches', ['file' => brandHubZip($entries), 'format' => 'tyto-public-v1'], brandHubHeaders($this->token, 'pack-dry'));
    $dry->assertStatus(202);
    $job = $this->getJson('/api/v1/brand-hub/jobs/'.$dry->json('job_id'), ['Authorization' => "Bearer {$this->token}"]);
    expect($job->json('status'))->toBe('dry_run_complete')
        ->and($job->json('valid'))->toBeTrue()
        ->and(collect($job->json('assets'))->pluck('path')->all())->toBe(['public/assets/032.png', 'public/assets/012.png'])
        ->and(count($repo['commits']))->toBe(1)
        ->and($repo['blob_posts'])->toBe(0);

    $this->post('/api/v1/brand-hub/batches', ['file' => brandHubZip($entries), 'format' => 'tyto-public-v1', 'dry_run' => 'false'], brandHubHeaders($this->token, 'pack-publish'))
        ->assertStatus(202);

    $files = brandHubFiles($repo);
    $published = json_decode($files['public/catalogue.json'], true);
    expect(count($repo['commits']))->toBe(2)
        ->and($files['public/assets/032.png'])->toBe($entries['TYTO_Dashboard/public/assets/032.png'])
        ->and($files['public/assets/001.png'])->toBe(brandHubPng(seed: 1))
        ->and(collect($published)->pluck('id')->all())->toBe(['001', '032', '012'])
        ->and($published[0])->toBe($existing[0])
        ->and($published[1]['status'])->toBe('Référence');
});

it('publie une archive manifest-v1', function () {
    $repo = fakeBrandHubGitHub();
    $manifest = ['schema_version' => 1, 'assets' => [
        ['path' => 'assets/032.png', 'metadata' => brandHubMeta()],
        ['path' => 'assets/040.png', 'metadata' => brandHubMeta(['id' => '040', 'platform' => 'mobile', 'theme' => 'paper-light'])],
    ]];
    $zip = brandHubZip(['manifest.json' => json_encode($manifest), 'assets/032.png' => brandHubPng(seed: 1), 'assets/040.png' => brandHubPng(seed: 2)]);

    $this->post('/api/v1/brand-hub/batches', ['file' => $zip, 'format' => 'manifest-v1', 'dry_run' => 'false'], brandHubHeaders($this->token, 'man'))->assertStatus(202);

    expect(brandHubFiles($repo))->toHaveKeys(['public/assets/dashboard/web/mineral-light/032-v1.png', 'public/assets/dashboard/mobile/paper-light/040-v1.png'])
        ->and(count($repo['commits']))->toBe(2);
});

it('ne publie rien pour une archive malveillante ou incomplète', function () {
    $repo = fakeBrandHubGitHub();
    $catalogue = json_encode([['id' => '032', 'title' => 'Cockpit', 'path' => 'assets/032.png']]);

    $this->post('/api/v1/brand-hub/batches', ['file' => brandHubZip(['../evil.png' => brandHubPng(), 'public/catalogue.json' => $catalogue]), 'format' => 'tyto-public-v1', 'dry_run' => 'false'], brandHubHeaders($this->token, 'evil'))
        ->assertStatus(422)->assertJsonPath('error.code', 'UNSAFE_ARCHIVE');

    $this->post('/api/v1/brand-hub/batches', ['file' => brandHubZip(['public/catalogue.json' => $catalogue]), 'format' => 'tyto-public-v1', 'dry_run' => 'false'], brandHubHeaders($this->token, 'missing'))
        ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_BATCH');

    $this->post('/api/v1/brand-hub/batches', ['file' => brandHubZip(['public/catalogue.json' => $catalogue, 'public/assets/032.png' => brandHubPng(), 'public/assets/inconnu.png' => brandHubPng()]), 'format' => 'tyto-public-v1', 'dry_run' => 'false'], brandHubHeaders($this->token, 'extra'))
        ->assertStatus(422)->assertJsonPath('error.details.0.message', 'Entrée non reconnue : fichier absent du catalogue.');

    expect(count($repo['commits']))->toBe(1)->and(BrandHubJob::count())->toBe(0);
});

it('relit la branche et republie si elle a bougé pendant la publication', function () {
    $repo = fakeBrandHubGitHub(rejectMoves: 1);
    $png = brandHubPng();

    $response = brandHubUpload($this, $this->token, 'race', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta());

    $files = brandHubFiles($repo);
    expect(BrandHubJob::find($response->json('job_id'))->status)->toBe('published')
        ->and($files['README.md'])->toBe('modifié ailleurs')
        ->and($files['public/assets/dashboard/web/mineral-light/032-v1.png'])->toBe($png);
});

it('réserve la publication aux jetons autorisés et les travaux à leur propriétaire', function () {
    fakeBrandHubGitHub();
    [, $checkOnly] = BrandHubToken::issue('Contrôle', canPublish: false);
    $png = brandHubPng();

    brandHubUpload($this, $checkOnly, 'p', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta())
        ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
    $dry = brandHubUpload($this, $checkOnly, 'd', UploadedFile::fake()->createWithContent('032.png', $png), brandHubMeta(), ['dry_run' => 'true']);
    $dry->assertStatus(202);

    $this->getJson('/api/v1/brand-hub/jobs/'.$dry->json('job_id'), ['Authorization' => "Bearer {$this->token}"])
        ->assertStatus(404)->assertJsonPath('error.code', 'JOB_NOT_FOUND');
});

it('limite les envois à 10 par minute et par jeton', function () {
    fakeBrandHubGitHub();
    foreach (range(1, 10) as $i) {
        $this->post('/api/v1/brand-hub/assets', [], brandHubHeaders($this->token, "k$i"))->assertStatus(400);
    }

    $this->post('/api/v1/brand-hub/assets', [], brandHubHeaders($this->token, 'k11'))
        ->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error.code', 'RATE_LIMITED');
});

it('crée, liste et révoque les jetons en ligne de commande', function () {
    $this->artisan('brand-hub:token', ['action' => 'create', 'name' => 'ChatGPT Design'])->assertSuccessful();
    $token = BrandHubToken::where('name', 'ChatGPT Design')->firstOrFail();
    expect($token->token_hash)->toHaveLength(64);

    $this->artisan('brand-hub:token', ['action' => 'revoke', 'name' => $token->id])->assertSuccessful();
    expect($token->refresh()->revoked_at)->not->toBeNull();
});

it('liste les maquettes publiées avec leur URL et leurs annotations ouvertes', function () {
    $repo = fakeBrandHubGitHub();
    brandHubUpload($this, $this->token, 'pub', UploadedFile::fake()->createWithContent('032.png', brandHubPng()), brandHubMeta());
    $auth = ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'];

    $this->postJson('/api/v1/brand-hub/annotations', [
        'asset_id' => '032', 'kind' => 'deviation', 'title' => 'Police Montserrat dans Dash4',
        'body' => 'Dash4 utilise Montserrat, la maquette Manrope/Inter.', 'dash4' => ['repo' => 'dash4-web', 'version' => '0.38.0'],
    ], $auth + ['Idempotency-Key' => 'ann-1'])->assertCreated()->assertJsonPath('annotation.id', 'ann-0001');

    $list = $this->getJson('/api/v1/brand-hub/assets?platform=web', $auth)->assertOk();
    expect($list->json('count'))->toBe(1)
        ->and($list->json('assets.0.url'))->toBe('https://tytobrand.netlify.app/assets/dashboard/web/mineral-light/032-v1.png')
        ->and($list->json('assets.0.annotations_open'))->toBe(1);

    $one = $this->getJson('/api/v1/brand-hub/assets/032', $auth)->assertOk();
    expect($one->json('annotations.0.author'))->toBe('ChatGPT');
    $this->getJson('/api/v1/brand-hub/assets/999', $auth)->assertStatus(404)->assertJsonPath('error.code', 'ASSET_NOT_FOUND');

    $annotations = json_decode(brandHubFiles($repo)['public/annotations.json'], true);
    expect($annotations[0])->toMatchArray(['id' => 'ann-0001', 'asset_id' => '032', 'kind' => 'deviation', 'status' => 'open']);
});

it('rejoue une annotation sans doublon et la marque réglée', function () {
    $repo = fakeBrandHubGitHub();
    $auth = ['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'];
    $payload = ['scope' => ['studio' => 'projects', 'platform' => 'web'], 'kind' => 'missing-data', 'title' => 'Référence PRT-… absente de Dash4'];

    $this->postJson('/api/v1/brand-hub/annotations', $payload, $auth + ['Idempotency-Key' => 'a'])->assertCreated();
    $this->postJson('/api/v1/brand-hub/annotations', $payload, $auth + ['Idempotency-Key' => 'a'])->assertCreated();
    expect(json_decode(brandHubFiles($repo)['public/annotations.json'], true))->toHaveCount(1);

    $this->postJson('/api/v1/brand-hub/annotations', ['kind' => 'request', 'title' => 'Sans cible'], $auth + ['Idempotency-Key' => 'b'])
        ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ANNOTATION');

    $this->patchJson('/api/v1/brand-hub/annotations/ann-0001', ['status' => 'resolved', 'resolution' => 'Champ retiré de la maquette', 'resolved_in_version' => 2], $auth)
        ->assertOk()->assertJsonPath('annotation.status', 'resolved');
    $this->getJson('/api/v1/brand-hub/annotations?status=open', $auth)->assertOk()->assertJsonPath('count', 0);
});

it('ouvre les lectures, ou tout, sans jeton en mode développement', function () {
    $repo = fakeBrandHubGitHub();

    config(['brandhub.access' => 'read']);
    $this->getJson('/api/v1/brand-hub/assets')->assertOk();
    $this->postJson('/api/v1/brand-hub/annotations', ['asset_id' => '032', 'kind' => 'request', 'title' => 'x'], ['Idempotency-Key' => 'r'])
        ->assertStatus(401);

    config(['brandhub.access' => 'open']);
    $response = $this->post('/api/v1/brand-hub/assets', ['file' => UploadedFile::fake()->createWithContent('032.png', brandHubPng()), 'metadata' => json_encode(brandHubMeta())], ['Idempotency-Key' => 'libre', 'Accept' => 'application/json']);
    $response->assertStatus(202);
    expect(BrandHubJob::find($response->json('job_id'))->token->name)->toBe('Accès libre (développement)')
        ->and(count($repo['commits']))->toBe(2);
    $this->getJson('/api/v1/brand-hub/health')->assertJsonPath('access', 'open');

    // Un jeton faux reste refusé, même en accès libre
    $this->getJson('/api/v1/brand-hub/assets', ['Authorization' => 'Bearer faux'])->assertStatus(401);
});

it('accepte la clé partagée du .env comme jeton', function () {
    fakeBrandHubGitHub();
    $key = str_repeat('k', 32);

    $this->getJson('/api/v1/brand-hub/assets', ['Authorization' => "Bearer $key"])->assertStatus(401);

    config(['brandhub.shared_key' => $key]);
    $this->getJson('/api/v1/brand-hub/assets', ['Authorization' => "Bearer $key"])->assertOk();
    $this->getJson('/api/v1/brand-hub/assets', ['Authorization' => 'Bearer '.str_repeat('x', 32)])->assertStatus(401);
    expect($this->getJson('/api/v1/brand-hub/health')->json('shared_key'))->toBeTrue()
        ->and($this->getJson('/api/v1/brand-hub/health')->getContent())->not->toContain($key);

    config(['brandhub.shared_key' => 'court']);
    $this->getJson('/api/v1/brand-hub/assets', ['Authorization' => 'Bearer court'])->assertStatus(401);
});

/** Appel JSON-RPC au serveur MCP. */
function brandHubMcp($test, string $method, array $params = [], string $url = '/api/v1/brand-hub/mcp', array $headers = [], int|string|null $id = 1)
{
    $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params] + ($id === null ? [] : ['id' => $id]);

    return $test->postJson($url, $message, $headers);
}

it('sert le protocole MCP par l\'adresse secrète : initialisation, outils, lecture', function () {
    fakeBrandHubGitHub();
    $key = str_repeat('m', 40);
    config(['brandhub.mcp_path_key' => $key]);
    $url = "/api/v1/brand-hub/mcp/$key";

    $init = brandHubMcp($this, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'chatgpt', 'version' => '1']], $url)->assertOk();
    expect($init->json('result.protocolVersion'))->toBe('2025-06-18')
        ->and($init->json('result.serverInfo.name'))->toBe('tyto-brand-hub')
        ->and($init->json('result.capabilities.tools'))->toBe(['listChanged' => false]);

    brandHubMcp($this, 'notifications/initialized', [], $url, id: null)->assertStatus(202);

    $tools = brandHubMcp($this, 'tools/list', [], $url)->assertOk();
    expect(collect($tools->json('result.tools'))->pluck('name')->all())
        ->toBe(['list_mockups', 'get_mockup', 'list_annotations', 'add_annotation', 'update_annotation', 'upload_mockup', 'get_publication']);

    $list = brandHubMcp($this, 'tools/call', ['name' => 'list_mockups', 'arguments' => []], $url)->assertOk();
    expect($list->json('result.isError'))->toBeFalse()->and($list->json('result.structuredContent.count'))->toBe(0);

    brandHubMcp($this, 'tools/call', ['name' => 'inconnu', 'arguments' => []], $url)->assertJsonPath('error.code', -32602);
    brandHubMcp($this, 'tools/list', [], '/api/v1/brand-hub/mcp/'.str_repeat('x', 40))->assertStatus(401);
    $this->get($url)->assertStatus(405);
});

it('publie une maquette et annote par les outils MCP', function () {
    $repo = fakeBrandHubGitHub();
    $key = str_repeat('m', 40);
    config(['brandhub.mcp_path_key' => $key]);
    $url = "/api/v1/brand-hub/mcp/$key";
    $png = brandHubPng();
    $args = ['metadata' => brandHubMeta(), 'filename' => '032.png', 'content_base64' => base64_encode($png)];

    $dry = brandHubMcp($this, 'tools/call', ['name' => 'upload_mockup', 'arguments' => $args], $url)->assertOk();
    expect($dry->json('result.structuredContent.status'))->toBe('dry_run_complete')->and(count($repo['commits']))->toBe(1);

    $published = brandHubMcp($this, 'tools/call', ['name' => 'upload_mockup', 'arguments' => $args + ['dry_run' => false]], $url)->assertOk();
    expect($published->json('result.structuredContent.status'))->toBe('published')
        ->and(brandHubFiles($repo)['public/assets/dashboard/web/mineral-light/032-v1.png'])->toBe($png);

    $bad = brandHubMcp($this, 'tools/call', ['name' => 'upload_mockup', 'arguments' => ['metadata' => brandHubMeta(['status' => 'validé']), 'filename' => '032.png', 'content_base64' => base64_encode($png)]], $url);
    expect($bad->json('result.isError'))->toBeTrue()->and($bad->json('result.content.0.text'))->toContain('INVALID_METADATA');

    $note = brandHubMcp($this, 'tools/call', ['name' => 'add_annotation', 'arguments' => ['asset_id' => '032', 'kind' => 'request', 'title' => 'Ajouter le thème Dark']], $url)->assertOk();
    expect($note->json('result.structuredContent.annotation.id'))->toBe('ann-0001')
        ->and($note->json('result.structuredContent.annotation.author'))->toBe('Connecteur MCP');

    brandHubMcp($this, 'tools/call', ['name' => 'update_annotation', 'arguments' => ['id' => 'ann-0001', 'status' => 'resolved']], $url)
        ->assertJsonPath('result.structuredContent.annotation.status', 'resolved');

    $mockup = brandHubMcp($this, 'tools/call', ['name' => 'get_mockup', 'arguments' => ['id' => '032', 'include_image' => true]], $url)->assertOk();
    expect($mockup->json('result.content.1.type'))->toBe('image')
        ->and(base64_decode($mockup->json('result.content.1.data')))->toBe($png);
});

it('refuse le MCP sans clé, ouvre la lecture seule en mode read', function () {
    fakeBrandHubGitHub();

    brandHubMcp($this, 'tools/list')->assertStatus(401);

    config(['brandhub.access' => 'read']);
    brandHubMcp($this, 'tools/call', ['name' => 'list_annotations', 'arguments' => []])->assertJsonPath('result.isError', false);
    $write = brandHubMcp($this, 'tools/call', ['name' => 'add_annotation', 'arguments' => ['asset_id' => '032', 'kind' => 'request', 'title' => 'x']]);
    expect($write->json('result.isError'))->toBeTrue()->and($write->json('result.content.0.text'))->toContain('UNAUTHENTICATED');

    brandHubMcp($this, 'tools/list', [], '/api/v1/brand-hub/mcp', ['Authorization' => 'Bearer faux'])->assertStatus(401);
});
