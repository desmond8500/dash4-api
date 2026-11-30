<?php

namespace App\Mail;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Impression par e-mail (HP ePrint, Epson Connect, Brother, Canon…) : le fichier en pièce jointe,
 * une fois par exemplaire, et un message vide — ces services impriment aussi le texte du message.
 */
class PrintMail extends Mailable
{
    public function __construct(
        public string $fileName,
        public string $data,
        public string $mime,
        public int $copies = 1,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->fileName);
    }

    public function content(): Content
    {
        return new Content(htmlString: '<html><body></body></html>');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        $base = pathinfo($this->fileName, PATHINFO_FILENAME);
        $ext = pathinfo($this->fileName, PATHINFO_EXTENSION);
        $files = [];
        for ($i = 1; $i <= $this->copies; $i++) {
            $name = $i === 1 ? $this->fileName : "{$base} ({$i})".($ext !== '' ? ".{$ext}" : '');
            $files[] = Attachment::fromData(fn () => $this->data, $name)->withMime($this->mime);
        }

        return $files;
    }
}
