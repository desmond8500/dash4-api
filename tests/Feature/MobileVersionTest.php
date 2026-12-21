<?php

use App\Http\Controllers\Api\V1\MobileVersionController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('donne la dernière application Android publiée, gardée en cache', function () {
    Cache::forget(MobileVersionController::CACHE_KEY);
    Http::fake([
        'api.github.com/repos/desmond8500/dash4-mobile/releases/tags/android-latest' => Http::response([
            'published_at' => '2026-12-21T12:00:00Z',
            'assets' => [
                ['name' => 'notes.txt', 'browser_download_url' => 'https://example.test/notes.txt'],
                ['name' => 'dash4-0.35.143.apk', 'browser_download_url' => 'https://github.com/desmond8500/dash4-mobile/releases/download/android-latest/dash4-0.35.143.apk'],
            ],
        ]),
    ]);

    $this->getJson('/api/v1/app/mobile-version')->assertOk()
        ->assertJsonPath('data.version', '0.35.143')
        ->assertJsonPath('data.build', 143)
        ->assertJsonPath('data.url', 'https://github.com/desmond8500/dash4-mobile/releases/download/android-latest/dash4-0.35.143.apk');
    $this->getJson('/api/v1/app/mobile-version')->assertJsonPath('data.build', 143);
    Http::assertSentCount(1);
});

it('ne renvoie rien si GitHub ne répond pas', function () {
    Cache::forget(MobileVersionController::CACHE_KEY);
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    $this->getJson('/api/v1/app/mobile-version')->assertOk()->assertJsonPath('data', null);
});
