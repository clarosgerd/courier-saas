<?php

namespace App\Listeners;

use App\Events\GuiaCreated;
use App\Models\User;
use App\Notifications\NewGuiaNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Reemplaza NotifyDispatchersOfNewShipment. */
class NotifyDispatchersOfNewGuia implements ShouldQueue
{
    public function handle(GuiaCreated $event): void
    {
        User::where('role', 'despachador')->get()->each(
            fn (User $despachador) => $despachador->notify(new NewGuiaNotification($event->guia)),
        );
    }
}
