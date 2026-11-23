<?php

namespace App\Mail;

use App\Models\Tenant;
use App\Support\UrlEmpresa;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Contraseña temporal nueva generada desde StageBACK -- se cambia obligatoriamente al ingresar. */
class AccesoRestablecido extends Mailable
{
    public string $empresa;

    public string $loginUrl;

    public function __construct(Tenant $tenant, public string $email, public string $passwordTemporal)
    {
        $this->empresa = $tenant->name ?? $tenant->id;
        $this->loginUrl = UrlEmpresa::para($tenant->dominioPrincipal(), '/login');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Nuevo acceso al panel de '.$this->empresa);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.acceso-restablecido');
    }
}
