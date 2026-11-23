<?php

namespace App\Mail;

use App\Models\SolicitudEmpresa;
use App\Support\UrlEmpresa;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Lleva la contraseña TEMPORAL del admin -- aceptable porque el panel obliga a cambiarla en el
 * primer ingreso (`debe_cambiar_password`). Nunca se guarda en ningún lado, solo viaja acá.
 */
class EmpresaAprobada extends Mailable
{
    public string $sitioUrl;

    public string $loginUrl;

    public function __construct(public SolicitudEmpresa $solicitud, public string $dominio, public string $passwordTemporal)
    {
        $this->sitioUrl = UrlEmpresa::para($dominio);
        $this->loginUrl = UrlEmpresa::para($dominio, '/login');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->solicitud->nombre_empresa.' ya está activa');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.empresa-aprobada');
    }
}
