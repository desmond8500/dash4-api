<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GET /api/v1/app/mobile-version — dernière application Android publiée (release GitHub
 * « android-latest » de dash4-mobile, fichier `dash4-<version>.<build>.apk`). Le mobile compare
 * ce numéro de build au sien pour proposer la mise à jour. Lue par l'API et gardée 10 minutes,
 * pour que les téléphones n'interrogent pas GitHub eux-mêmes. Sans connexion : rien de sensible.
 */
class MobileVersionController extends Controller
{
    public const CACHE_KEY = 'mobile-version.android';

    public function __invoke(): JsonResponse
    {
        $latest = Cache::get(self::CACHE_KEY);
        if ($latest === null) {
            $latest = $this->fetch();
            // Échec : on réessaiera dans une minute plutôt que dans dix
            Cache::put(self::CACHE_KEY, $latest ?: [], $latest ? 600 : 60);
        }

        return response()->json(['data' => $latest ?: null]);
    }

    /** @return array{version: string, build: int, url: string, published_at: ?string}|null */
    private function fetch(): ?array
    {
        $repo = config('services.mobile_release.repository');
        $tag = config('services.mobile_release.tag');
        try {
            $response = Http::acceptJson()->timeout(10)
                ->withHeaders(['User-Agent' => 'dash4-api'])
                ->get("https://api.github.com/repos/{$repo}/releases/tags/{$tag}");
        } catch (Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }

        foreach ($response->json('assets') ?? [] as $asset) {
            if (preg_match('/^dash4-((?:\d+\.)+(\d+))\.apk$/', (string) ($asset['name'] ?? ''), $m)) {
                return [
                    'version' => $m[1],
                    'build' => (int) $m[2],
                    'url' => (string) $asset['browser_download_url'],
                    'published_at' => $response->json('published_at'),
                ];
            }
        }

        return null;
    }
}
