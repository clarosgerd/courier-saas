<?php

namespace App\Listeners;

use App\Events\GuiaStatusChanged;
use App\Notifications\GuiaStatusUpdated;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Reemplaza SendShipmentStatusNotification. */
class SendGuiaStatusNotification implements ShouldQueue
{
    public function handle(GuiaStatusChanged $event): void
    {
        $event->guia->courier?->notify(
            new GuiaStatusUpdated($event->guia, $event->estadoAnterior),
        );
    }
}
