<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** ADM-06 F2 -- resumen diario de alertas de la flota (documentos, mantenimientos, vehículos no aptos). */
class AlertasFlota extends Mailable
{
    /** @param  Collection<int, array{tipo: string, nivel: string, vehiculo: array, detalle: string, fecha: ?string}>  $alertas */
    public function __construct(
        public string $empresa,
        public Collection $alertas,
    ) {}

    public function envelope(): Envelope
    {
        $altas = $this->alertas->where('nivel', 'ALTA')->count();

        return new Envelope(subject: "{$this->empresa}: {$this->alertas->count()} alerta(s) de flota".($altas ? " · {$altas} urgente(s)" : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.alertas-flota');
    }
}
