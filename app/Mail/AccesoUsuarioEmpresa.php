<?php

namespace App\Mail;

use App\Models\Rol;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * StageADMIN -- acceso de un usuario de la empresa: invitación (`invitacion`) o contraseña nueva
 * generada por un admin (`restablecido`). La contraseña es temporal: se cambia en el primer ingreso.
 */
class AccesoUsuarioEmpresa extends Mailable
{
    public string $empresa;

    public string $dominio;

    public string $rol;

    public function __construct(Tenant $tenant, public User $usuario, public string $passwordTemporal, public string $motivo = 'invitacion')
    {
        $this->empresa = $tenant->name ?? $tenant->id;
        $this->dominio = $tenant->dominioPrincipal();
        $this->rol = Rol::where('codigo', $usuario->role)->value('nombre') ?? explode(':', User::ROLES[$usuario->role] ?? $usuario->role)[0];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->motivo === 'invitacion'
            ? "Te dieron acceso a {$this->empresa}"
            : "Nuevo acceso a {$this->empresa}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.acceso-usuario-empresa');
    }
}
