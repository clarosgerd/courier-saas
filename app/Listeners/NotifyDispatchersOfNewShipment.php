<?php

namespace App\Listeners;

use App\Events\ShipmentCreated;
use App\Models\User;
use App\Notifications\NewShipmentNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyDispatchersOfNewShipment implements ShouldQueue
{
    public function handle(ShipmentCreated $event): void
    {
        User::where('role', 'despachador')->get()->each(
            fn (User $despachador) => $despachador->notify(new NewShipmentNotification($event->shipment)),
        );
    }
}
