<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\PortalMessage;
use App\Support\MailProjects;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Espace client : l'équipe a répondu à une question sur un devis. Le texte se lit dans l'espace, pas dans l'e-mail. */
class PortalReplyNotification extends Notification
{
    public function __construct(public PortalMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = Company::current()->name ?: 'Dash4';
        $quote = $this->message->quote;
        $projects = MailProjects::quote($quote);

        return (new MailMessage)
            ->subject($projects->subject("{$company} — réponse sur le devis {$quote->number}"))
            ->greeting("Bonjour {$notifiable->name},")
            ->line("{$this->message->author_name} vous a répondu au sujet du devis {$quote->number}{$projects->text()}.")
            ->action('Lire la réponse', config('dash4.web_url')."/client/devis/{$quote->id}")
            ->salutation("— {$company}");
    }
}
