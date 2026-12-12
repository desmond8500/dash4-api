<?php

namespace App\Support\BrandHub;

use App\Models\BrandHubJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Suivi du déploiement Netlify d'un commit publié : « published » ne veut dire que « commit GitHub vérifié ».
 * Avec un jeton Netlify : état du déploiement du commit. Dans tous les cas, « ready » seulement quand chaque
 * fichier publié est servi par le site avec la bonne empreinte SHA-256.
 */
class DeploymentChecker
{
    private const INTERVAL = 15;      // secondes entre deux contrôles

    private const GIVE_UP = 30 * 60;  // au-delà : « unknown »

    public function refresh(BrandHubJob $job): void
    {
        if ($job->status !== 'published' || ! in_array($job->deployment_status, ['pending', 'unknown'], true)) {
            return;
        }
        if ($job->deployment_checked_at && $job->deployment_checked_at->diffInSeconds(now()) < self::INTERVAL) {
            return;
        }

        $status = $this->netlifyState($job->commit_sha);
        if ($status === 'failed') {
            $job->update(['deployment_status' => 'failed', 'deployment_checked_at' => now()]);

            return;
        }
        if ($status !== 'pending' && $this->filesServed($job)) {
            $job->update(['deployment_status' => 'ready', 'deployment_checked_at' => now()]);

            return;
        }

        $late = $job->finished_at && $job->finished_at->diffInSeconds(now()) > self::GIVE_UP;
        $job->update(['deployment_status' => $late ? 'unknown' : 'pending', 'deployment_checked_at' => now()]);
    }

    /** ready / pending / failed selon Netlify, ou null sans configuration Netlify. */
    private function netlifyState(?string $commit): ?string
    {
        $token = config('brandhub.netlify.token');
        $site = config('brandhub.netlify.site_id');
        if (! $token || ! $site || ! $commit) {
            return null;
        }
        try {
            $deploys = Http::withToken($token)->acceptJson()->timeout(20)
                ->get("https://api.netlify.com/api/v1/sites/$site/deploys", ['per_page' => 30]);
        } catch (ConnectionException) {
            return 'pending';
        }
        if ($deploys->failed()) {
            return null;
        }
        foreach ((array) $deploys->json() as $deploy) {
            if (($deploy['commit_ref'] ?? null) === $commit) {
                return match ($deploy['state'] ?? '') {
                    'ready' => 'ready',
                    'error', 'rejected' => 'failed',
                    default => 'pending',
                };
            }
        }

        return 'pending';
    }

    private function filesServed(BrandHubJob $job): bool
    {
        foreach ($job->result['assets'] ?? [] as $asset) {
            if (! $asset['url']) {
                return false;
            }
            try {
                $response = Http::timeout(60)->withHeaders(['Cache-Control' => 'no-cache'])->get($asset['url'].'?v='.substr($asset['sha256'], 0, 12));
            } catch (ConnectionException) {
                return false;
            }
            if (! $response->successful() || hash('sha256', $response->body()) !== $asset['sha256']) {
                return false;
            }
        }

        return true;
    }
}
