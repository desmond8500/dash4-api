<?php

namespace App\Console\Commands;

use App\Support\Scans\ScanImporter;
use Illuminate\Console\Command;

/** Relève les scans de l'imprimante réseau (boîte SCANS_… et dossier SCANS_DROP_PATH) ; planifiée toutes les 5 minutes. */
class FetchScans extends Command
{
    protected $signature = 'scans:fetch';

    protected $description = 'Relève les documents scannés envoyés par les imprimantes réseau';

    public function handle(): int
    {
        if (! ScanImporter::mailboxConfigured() && ! ScanImporter::folderConfigured()) {
            $this->warn('Scans non configurés (SCANS_HOST et SCANS_USERNAME, ou SCANS_DROP_PATH).');

            return self::SUCCESS;
        }
        $result = ScanImporter::run();
        $this->info("{$result['imported']} scan(s) importé(s), {$result['skipped']} déjà reçu(s).");
        if ($result['failed']) {
            $this->warn("{$result['failed']} fichier(s) ou e-mail(s) illisible(s) (détail dans storage/logs).");
        }
        foreach ($result['errors'] as $error) {
            $this->error($error);
        }

        return $result['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
