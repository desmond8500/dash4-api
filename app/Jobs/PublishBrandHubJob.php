<?php

namespace App\Jobs;

use App\Support\BrandHub\Publisher;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Publication d'un envoi au Brand Hub, lancée juste après la réponse 202 (pas de processus permanent sur alwaysdata).
 * Si elle n'a pas pu s'exécuter, la tâche planifiée « brand-hub:process » reprend les travaux en attente.
 */
class PublishBrandHubJob
{
    use Dispatchable;

    public function __construct(public string $jobId) {}

    public function handle(Publisher $publisher): void
    {
        $publisher->process($this->jobId);
    }
}
