<?php

namespace App\Listeners;

use App\Events\ShipmentCourierAssigned;
use App\Notifications\ShipmentCourierAssignedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyCourierOfAssignment implements ShouldQueue
{
    public function handle(ShipmentCourierAssigned $event): void
    {
        $event->shipment->courier?->notify(
            new ShipmentCourierAssignedNotification($event->shipment),
        );
    }
}
