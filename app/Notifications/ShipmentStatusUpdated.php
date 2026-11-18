<?php

namespace App\Notifications;

use App\Models\Shipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Bandeja offline-safe para el mensajero (canal database) + aviso en tiempo real si esta
 * conectado (broadcast) + respaldo por correo (mail). Las 3 vistas (toMail/toArray/
 * broadcast) comparten el mismo dato, solo cambia el formato.
 *
 * Los canales por estado NO son siempre los 3 -- siguen la matriz de disparo del
 * charter, que es selectiva: "Paquete en camino" no va a la bandeja (database)
 * del mensajero (ya la tiene desde que se le asigno la ruta, T20
 * ShipmentCourierAssignedNotification), y "Ruta asignada"/"en camino" no
 * generan ese evento especifico aca (vienen de otros disparadores); esta
 * notificacion cubre especificamente los estados que SI estan en la matriz
 * como genericos de "status": en_transito, entregado y fallido/cancelado.
 */
class ShipmentStatusUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    private const CHANNELS_BY_STATUS = [
        'in_transit' => ['broadcast', 'mail'],
        'delivered' => ['database', 'broadcast', 'mail'],
        'failed' => ['database', 'broadcast', 'mail'],
        'cancelled' => ['database', 'broadcast', 'mail'],
    ];

    public function __construct(
        public Shipment $shipment,
        public string $previousStatus,
    ) {}

    public function via(object $notifiable): array
    {
        return self::CHANNELS_BY_STATUS[$this->shipment->status] ?? ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'shipment_id' => $this->shipment->id,
            'tracking_number' => $this->shipment->tracking_number,
            'previous_status' => $this->previousStatus,
            'status' => $this->shipment->status,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Guía {$this->shipment->tracking_number}: {$this->shipment->status}")
            ->line("La guía {$this->shipment->tracking_number} cambió de \"{$this->previousStatus}\" a \"{$this->shipment->status}\".")
            ->line("Destinatario: {$this->shipment->recipient_name}, {$this->shipment->destination_city}.");
    }
}
