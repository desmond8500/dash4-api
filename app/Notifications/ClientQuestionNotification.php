<?php

namespace App\Notifications;

use App\Models\PortalMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** Un client pose une question sur un devis depuis son espace. */
class ClientQuestionNotification extends Notification
{
    public function __construct(public PortalMessage $message) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $quote = $this->message->quote;

        return [
            'kind' => 'quote.question',
            'quote_id' => $quote->id,
            'title' => "Question du client sur le devis {$quote->number}",
            'body' => "{$this->message->author_name} : ".Str::limit($this->message->body, 140),
        ];
    }
}
