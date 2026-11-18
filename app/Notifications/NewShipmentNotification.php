<?php

namespace App\Notifications;

use App\Models\Shipment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Fila "Nueva guía creada por comercio" de la matriz del charter: database para
 * despachadores + broadcast al panel. Sin 'mail' -- la matriz pide un
 * "comprobante al remitente", pero `shipments` solo guarda nombre/telefono/
 * direccion del remitente, no un email (es texto para imprimir en la guia, ver
 * la migracion de T18); mandar ese comprobante queda pendiente de que exista un
 * dato real a donde mandarlo.
 */
class NewShipmentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Shipment $shipment,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'shipment_id' => $this->shipment->id,
            'tracking_number' => $this->shipment->tracking_number,
            'origin_city' => $this->shipment->origin_city,
            'destination_city' => $this->shipment->destination_city,
        ];
    }
}
