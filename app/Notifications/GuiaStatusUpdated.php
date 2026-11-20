<?php

namespace App\Notifications;

use App\Models\Guia;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reemplaza ShipmentStatusUpdated. Misma matriz de disparo del charter,
 * traducida a los códigos reales de estado_tracking (RUT=en camino,
 * ENT=entregado, NEN=intento fallido, ANU=anulado) -- antes eran
 * in_transit/delivered/failed/cancelled sobre `shipments.status`.
 */
class GuiaStatusUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    private const CANALES_POR_ESTADO = [
        'RUT' => ['broadcast', 'mail'],
        'ENT' => ['database', 'broadcast', 'mail'],
        'NEN' => ['database', 'broadcast', 'mail'],
        'ANU' => ['database', 'broadcast', 'mail'],
    ];

    public function __construct(
        public Guia $guia,
        public string $estadoAnterior,
    ) {}

    public function via(object $notifiable): array
    {
        return self::CANALES_POR_ESTADO[$this->guia->estado] ?? ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'guia_id' => $this->guia->id,
            'numero' => $this->guia->numero,
            'estado_anterior' => $this->estadoAnterior,
            'estado' => $this->guia->estado,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Guía {$this->guia->numero}: {$this->guia->estado}")
            ->line("La guía {$this->guia->numero} cambió de \"{$this->estadoAnterior}\" a \"{$this->guia->estado}\".")
            ->line("Destinatario: {$this->guia->destinatario['nombre']}, {$this->guia->ciudadDestino?->nombre}.");
    }
}
