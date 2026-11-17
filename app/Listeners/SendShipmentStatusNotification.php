<?php

namespace App\Listeners;

use App\Events\ShipmentStatusChanged;
use App\Notifications\ShipmentStatusUpdated;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendShipmentStatusNotification implements ShouldQueue
{
    public function handle(ShipmentStatusChanged $event): void
    {
        $event->shipment->courier?->notify(
            new ShipmentStatusUpdated($event->shipment, $event->previousStatus),
        );
    }
}
