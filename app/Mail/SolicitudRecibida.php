<?php

namespace App\Mail;

use App\Models\SolicitudEmpresa;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Acuse al contacto que llenó el registro público. */
class SolicitudRecibida extends Mailable
{
    public function __construct(public SolicitudEmpresa $solicitud) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Recibimos la solicitud de '.$this->solicitud->nombre_empresa);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.solicitud-recibida');
    }
}
