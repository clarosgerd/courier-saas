<?php

namespace App\Notifications;

use App\Models\Guia;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Reemplaza ShipmentCourierAssignedNotification -- "Ruta asignada a mensajero": database + broadcast, sin mail. */
class GuiaCourierAssignedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Guia $guia,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'guia_id' => $this->guia->id,
            'numero' => $this->guia->numero,
            'origin_city' => $this->guia->ciudadOrigen?->nombre,
            'destination_city' => $this->guia->ciudadDestino?->nombre,
        ];
    }
}
