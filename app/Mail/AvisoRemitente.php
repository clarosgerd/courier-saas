<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** StageCLI: aviso al remitente de un cambio en su envío (según sus preferencias de notificación). */
class AvisoRemitente extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $empresa,
        public string $numero,
        public string $evento,
        public string $estado,
        public ?string $destinatario,
        public string $enlace,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Tu envío {$this->numero}: {$this->estado}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.aviso-remitente');
    }
}
