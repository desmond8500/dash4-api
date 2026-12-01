<?php

namespace App\Console\Commands;

use App\Models\Badge;
use App\Models\BadgeTemplate;
use App\Models\User;
use App\Notifications\BadgeNotification;
use Illuminate\Console\Command;

/**
 * Chaque matin : passe à « expiré » les badges imprimés ou remis dont la date de validité est passée, puis
 * prévient ceux qui gèrent les badges (`badges.update`, et qui voient le badge) des badges qui expirent dans
 * les 30 jours — une alerte par badge et par date de validité, regroupée par modèle.
 */
class ExpireBadges extends Command
{
    public const WARNING_DAYS = 30;

    protected $signature = 'badges:expire';

    protected $description = 'Badges expirés, et alerte 30 jours avant l\'expiration';

    public function handle(): int
    {
        $expired = 0;
        Badge::query()->whereIn('status', ['printed', 'given'])->whereNotNull('valid_until')->whereDate('valid_until', '<', today())
            ->chunkById(200, function ($badges) use (&$expired) {
                foreach ($badges as $badge) {
                    $badge->moveTo('expired', null, 'Date de validité passée');
                    $expired++;
                }
            });

        $soon = Badge::query()->with(['holder', 'project'])
            ->whereIn('status', Badge::ACTIVE)->whereNull('expiry_notified_at')->whereNotNull('valid_until')
            ->whereDate('valid_until', '>=', today())->whereDate('valid_until', '<=', today()->addDays(self::WARNING_DAYS))
            ->orderBy('valid_until')->get();
        $managers = User::permission('badges.update')->where('is_active', true)->get();
        $templates = BadgeTemplate::withTrashed()->whereKey($soon->pluck('badge_template_id')->filter()->unique())->get()->keyBy('id');

        foreach ($soon->groupBy(fn (Badge $b) => (int) $b->badge_template_id) as $templateId => $group) {
            foreach ($managers as $user) {
                $mine = $group->filter(fn (Badge $b) => $user->can('view', $b))->values();
                if ($mine->isNotEmpty()) {
                    $user->notify(new BadgeNotification($templates[$templateId] ?? null, $mine->map->fullName()->all(), $mine->first()->valid_until->toDateString()));
                }
            }
        }
        Badge::query()->whereKey($soon->pluck('id'))->update(['expiry_notified_at' => now()]);

        $this->info("{$expired} badge(s) expiré(s), {$soon->count()} badge(s) signalé(s) avant expiration.");

        return self::SUCCESS;
    }
}
