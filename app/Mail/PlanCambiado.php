<?php

namespace App\Mail;

use App\Models\Plan;
use App\Models\Tenant;
use App\Support\UrlEmpresa;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso a los admins de la empresa cuando StageBACK le cambia el plan. Sin cobro todavía: es informativo. */
class PlanCambiado extends Mailable
{
    public string $empresa;

    public string $loginUrl;

    public function __construct(Tenant $tenant, public ?Plan $anterior, public ?Plan $nuevo)
    {
        $this->empresa = $tenant->name ?? $tenant->id;
        $this->loginUrl = UrlEmpresa::para($tenant->dominioPrincipal(), '/admin');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->nuevo
            ? "{$this->empresa} ahora tiene el plan {$this->nuevo->name}"
            : "{$this->empresa} ya no tiene un plan asignado");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.plan-cambiado');
    }
}
