<?php

namespace App\Support\BrandHub;

use App\Models\BrandHubJob;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Traitement d'un travail : relecture du catalogue GitHub, plan (doublons, versions, collisions),
 * puis — hors dry run — un commit unique pour les ressources et le catalogue.
 * Aucun commit partiel : tant que la branche n'a pas avancé, rien n'est publié.
 */
class Publisher
{
    private const ATTEMPTS = 3;

    /** Prend en charge le travail s'il est encore en attente (une seule exécution, même en cas d'appels concurrents). */
    public function process(string $jobId): void
    {
        $claimed = BrandHubJob::query()->whereKey($jobId)->where('status', 'queued')
            ->update(['status' => 'validating', 'started_at' => now(), 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }

        $job = BrandHubJob::findOrFail($jobId);
        try {
            $this->run($job);
        } catch (BrandHubException $e) {
            $this->fail($job, [$e->toError()]);
        } catch (Throwable $e) {
            report($e);
            $this->fail($job, [['code' => 'INTERNAL_ERROR', 'message' => 'Erreur interne pendant la publication.', 'details' => []]]);
        } finally {
            File::deleteDirectory($job->workDir());
        }
    }

    private function run(BrandHubJob $job): void
    {
        $github = GitHubRepository::fromConfig();
        $items = $job->payload['items'];
        $publicUrl = (string) config('brandhub.public_url');

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $snapshot = $github->snapshot();
            $plan = Planner::plan($items, $snapshot['catalogue'], $snapshot['tree'], $publicUrl);

            if ($job->dry_run) {
                $job->update([
                    'status' => 'dry_run_complete',
                    'result' => $this->result($job, $plan, $snapshot['head'], null) + ['valid' => $plan['conflicts'] === []],
                    'errors' => $plan['conflicts'],
                    'finished_at' => now(),
                ]);
                $this->log($job, 'dry_run_complete');

                return;
            }

            if ($plan['conflicts']) {
                throw new BrandHubException(409, 'COLLISION', 'Conflit avec le catalogue publié : rien n\'a été publié.', $plan['conflicts']);
            }

            if (! $plan['changed']) {
                $job->update([
                    'status' => 'published',
                    'commit_sha' => null,
                    'deployment_status' => 'pending',
                    'result' => $this->result($job, $plan, $snapshot['head'], null) + ['message' => 'Aucun changement : tout est déjà publié.'],
                    'errors' => [],
                    'finished_at' => now(),
                ]);
                $this->log($job, 'unchanged');

                return;
            }

            $job->update(['status' => 'publishing']);
            $expected = [];
            foreach ($plan['writes'] as $path => $abs) {
                $expected[$path] = $github->createBlob((string) file_get_contents($abs));
            }
            $catalogue = Planner::encodeCatalogue($plan['catalogue']);
            $expected['public/catalogue.json'] = $github->createBlob($catalogue);

            $ids = array_map(fn ($a) => $a['id'], array_filter($plan['assets'], fn ($a) => $a['action'] !== 'unchanged'));
            $message = sprintf('Brand Hub : %s (%s)', count($ids) === 1 ? 'maquette '.reset($ids) : count($ids).' maquettes', $job->id);
            $commit = $github->commit($snapshot['head'], $snapshot['tree_sha'], $expected, $message);

            if (! $github->moveBranch($commit['commit'])) {
                continue; // branche modifiée entre-temps : relire et refaire le plan
            }
            $github->verify($commit['commit'], $commit['tree'], $expected);

            $job->update([
                'status' => 'published',
                'commit_sha' => $commit['commit'],
                'deployment_status' => 'pending',
                'result' => $this->result($job, $plan, $snapshot['head'], $commit['commit']),
                'errors' => [],
                'finished_at' => now(),
            ]);
            $this->log($job, 'published');

            return;
        }

        throw BrandHubException::conflict('CONCURRENT_UPDATE', 'La branche a été modifiée pendant la publication ; renvoyer la requête avec une nouvelle clé d\'idempotence.');
    }

    private function result(BrandHubJob $job, array $plan, string $head, ?string $commit): array
    {
        return [
            'assets' => $plan['assets'],
            'catalogue_entries' => count($plan['catalogue']),
            'base_commit' => $head,
            'commit_sha' => $commit,
        ];
    }

    private function fail(BrandHubJob $job, array $errors): void
    {
        $job->update(['status' => 'failed', 'errors' => $errors, 'finished_at' => now()]);
        $this->log($job, 'failed', ['codes' => array_column($errors, 'code')]);
    }

    private function log(BrandHubJob $job, string $outcome, array $extra = []): void
    {
        Log::info('brand-hub', [
            'job' => $job->id,
            'request_id' => $job->payload['request_id'] ?? null,
            'kind' => $job->kind,
            'dry_run' => $job->dry_run,
            'files' => array_map(fn ($i) => ['id' => $i['id'], 'sha256' => $i['file']['sha256'], 'size' => $i['file']['size']], $job->payload['items'] ?? []),
            'outcome' => $outcome,
            'commit' => $job->commit_sha,
        ] + $extra);
    }
}
