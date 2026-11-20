<?php

namespace App\Listeners;

use App\Events\GuiaCourierAssigned;
use App\Notifications\GuiaCourierAssignedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Reemplaza NotifyCourierOfAssignment. */
class NotifyCourierOfGuiaAssignment implements ShouldQueue
{
    public function handle(GuiaCourierAssigned $event): void
    {
        $event->guia->courier?->notify(
            new GuiaCourierAssignedNotification($event->guia),
        );
    }
}
