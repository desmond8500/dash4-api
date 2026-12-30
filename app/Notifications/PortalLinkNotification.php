<?php

namespace App\Notifications;

use App\Models\Company;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Espace client : invitation, ou mot de passe oublié. */
class PortalLinkNotification extends Notification
{
    public function __construct(public string $url, public bool $invitation) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = Company::current()->name ?: 'Dash4';
        $mail = (new MailMessage)->greeting("Bonjour {$notifiable->name},");

        return ($this->invitation
            ? $mail->subject("{$company} — votre espace client")
                ->line("{$company} vous ouvre un espace client pour consulter vos devis et suivre l'avancement de vos projets.")
                ->action('Choisir mon mot de passe', $this->url)
                ->line("Ce lien est valable 7 jours et ne sert qu'une fois.")
            : $mail->subject("{$company} — nouveau mot de passe")
                ->line('Vous avez demandé à changer le mot de passe de votre espace client.')
                ->action('Choisir un nouveau mot de passe', $this->url)
                ->line("Ce lien est valable 60 minutes et ne sert qu'une fois.")
                ->line("Si vous n'avez rien demandé, ignorez ce message : votre mot de passe ne change pas."))
            ->salutation("— {$company}");
    }
}
