<?php

namespace App\Console\Commands;

use App\Models\Badge;
use Illuminate\Console\Command;

/** Passe à « expiré » les badges imprimés ou remis dont la date de validité est passée (chaque matin). */
class ExpireBadges extends Command
{
    protected $signature = 'badges:expire';

    protected $description = 'Marque comme expirés les badges dont la date de validité est passée';

    public function handle(): int
    {
        $count = 0;
        Badge::query()->whereIn('status', ['printed', 'given'])->whereNotNull('valid_until')->whereDate('valid_until', '<', today())
            ->chunkById(200, function ($badges) use (&$count) {
                foreach ($badges as $badge) {
                    $badge->moveTo('expired', null, 'Date de validité passée');
                    $count++;
                }
            });
        $this->info("{$count} badge(s) expiré(s).");

        return self::SUCCESS;
    }
}
