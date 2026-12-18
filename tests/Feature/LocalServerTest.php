<?php

use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

it('envoie une copie de la base et la liste des fichiers au serveur local, aux administrateurs seulement', function () {
    $admin = userWithRole('admin');
    Storage::disk('local')->put('documents/plan.pdf', 'plan');
    Storage::disk('local')->put('backups/dash4-base-20260101-023000.sql.gz', 'x');
    Storage::disk('public')->put('clients/logos/logo.png', 'logo');

    foreach (['manager', 'accountant', 'technician'] as $role) {
        Sanctum::actingAs(userWithRole($role));
        $this->getJson('/api/v1/local-server/files')->assertForbidden();
        $this->get('/api/v1/local-server/database')->assertForbidden();
    }

    Sanctum::actingAs($admin);
    $this->getJson('/api/v1/local-server/status')->assertOk()->assertJsonPath('data.read_only', false);

    $response = $this->get('/api/v1/local-server/database')->assertOk();
    $sql = gzdecode(file_get_contents($response->baseResponse->getFile()->getPathname()));
    expect($sql)->toContain('CREATE TABLE')->toContain($admin->email);
    expect(Storage::disk('local')->files('backups'))->toHaveCount(1); // la copie n'est pas gardée

    $paths = collect($this->getJson('/api/v1/local-server/files')->assertOk()->json('data'))
        ->map(fn ($f) => $f['disk'].':'.$f['path'])->sort()->values()->all();
    expect($paths)->toBe(['local:documents/plan.pdf', 'public:clients/logos/logo.png']);

    $this->get('/api/v1/local-server/files/local/documents/plan.pdf')->assertOk();
    $this->get('/api/v1/local-server/files/public/clients/logos/logo.png')->assertOk();
    $this->get('/api/v1/local-server/files/local/backups/dash4-base-20260101-023000.sql.gz')->assertNotFound();
    $this->get('/api/v1/local-server/files/local/documents/../.env')->assertNotFound();
    $this->get('/api/v1/local-server/files/local/absent.pdf')->assertNotFound();
});

it('en mode local, permet de consulter et de se connecter mais refuse les modifications', function () {
    config(['dash4.read_only' => true]);
    $admin = userWithRole('admin', ['email' => 'admin@example.com']);

    $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('mode', 'local')->assertHeader('X-Dash4-Mode', 'local');
    $token = $this->postJson('/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => 'password', 'device_name' => 'Tests'])
        ->assertOk()->json('token');

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertHeader('X-Dash4-Mode', 'local');
    $this->withToken($token)->patchJson('/api/v1/me', ['firstname' => 'Nouveau'])
        ->assertStatus(503)
        ->assertJsonPath('message', \App\Http\Middleware\LocalReadOnlyMode::MESSAGE);
    expect($admin->fresh()->firstname)->not->toBe('Nouveau');
    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
});

it('sur le serveur principal, ne change rien', function () {
    $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('mode', 'online')->assertHeaderMissing('X-Dash4-Mode');
});
