<?php

namespace App\Console\Commands;

use App\Models\BrandHubJob;
use App\Support\BrandHub\Publisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Filet de sécurité de la publication (pas de processus permanent sur alwaysdata) : reprend les travaux restés
 * en attente plus d'une minute, marque en échec ceux bloqués en cours de traitement, nettoie les fichiers temporaires.
 */
class ProcessBrandHubJobs extends Command
{
    protected $signature = 'brand-hub:process';

    protected $description = 'Reprise des envois au Brand Hub en attente et nettoyage des fichiers temporaires';

    public function handle(Publisher $publisher): int
    {
        BrandHubJob::query()->where('status', 'queued')->where('created_at', '<', now()->subMinute())->orderBy('created_at')->limit(5)
            ->pluck('id')->each(fn (string $id) => $publisher->process($id));

        BrandHubJob::query()->whereIn('status', ['validating', 'publishing'])->where('started_at', '<', now()->subMinutes(30))->get()
            ->each(function (BrandHubJob $job) {
                $job->update(['status' => 'failed', 'finished_at' => now(), 'errors' => [[
                    'code' => 'TIMEOUT', 'message' => 'Traitement interrompu ; vérifier le dépôt puis renvoyer avec une nouvelle clé d\'idempotence.', 'details' => [],
                ]]]);
                File::deleteDirectory($job->workDir());
            });

        // Dossiers temporaires orphelins (plus d'une heure, travail terminé ou inexistant)
        $root = config('brandhub.work_dir');
        if (is_dir($root)) {
            foreach (File::directories($root) as $dir) {
                $job = BrandHubJob::find(basename($dir));
                if (filemtime($dir) < time() - 3600 && (! $job || ! in_array($job->status, ['queued', 'validating', 'publishing'], true))) {
                    File::deleteDirectory($dir);
                }
            }
        }

        return self::SUCCESS;
    }
}
