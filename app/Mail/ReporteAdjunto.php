<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** ADM-17 -- reporte programado: el archivo (Excel o PDF) como adjunto. */
class ReporteAdjunto extends Mailable
{
    public function __construct(
        public string $empresa,
        public string $reporte,
        public array $periodo,
        public string $ruta,
        public string $nombreArchivo,
        public string $mime,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->reporte} · {$this->empresa} ({$this->periodo['desde']} al {$this->periodo['hasta']})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.reporte-adjunto');
    }

    public function attachments(): array
    {
        return [Attachment::fromPath($this->ruta)->as($this->nombreArchivo)->withMime($this->mime)];
    }
}
