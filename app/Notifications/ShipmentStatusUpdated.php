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
 */
class ShipmentStatusUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Shipment $shipment,
        public string $previousStatus,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast', 'mail'];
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
