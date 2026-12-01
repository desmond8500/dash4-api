<?php

namespace App\Notifications;

use App\Models\BadgeTemplate;
use Illuminate\Notifications\Notification;

/** Badges d'un modèle qui expirent dans les 30 jours (une alerte par badge et par date de validité). */
class BadgeNotification extends Notification
{
    /** @param  list<string>  $names  personnes concernées */
    public function __construct(public ?BadgeTemplate $template, public array $names, public string $firstDate) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $count = count($this->names);
        $model = $this->template?->name ?? 'sans modèle';
        $who = implode(', ', array_slice($this->names, 0, 5)).($count > 5 ? ' et '.($count - 5).' autre(s)' : '');
        $date = \Illuminate\Support\Carbon::parse($this->firstDate)->format('d/m/Y');

        return [
            'kind' => 'badge.expiring',
            'badge_template_id' => $this->template?->id,
            'title' => $count > 1 ? "{$count} badges « {$model} » expirent bientôt" : "Badge « {$model} » à renouveler",
            'body' => "{$who} : badge valable jusqu'au {$date}".($count > 1 ? ' au plus tôt' : '').'.',
        ];
    }
}
