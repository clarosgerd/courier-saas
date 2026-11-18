<?php

namespace App\Listeners;

use App\Events\SettlementApproved;
use App\Notifications\SettlementApprovedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class NotifyCourierOfSettlementApproval implements ShouldQueue
{
    public function handle(SettlementApproved $event): void
    {
        $event->settlement->courier?->notify(
            new SettlementApprovedNotification($event->settlement),
        );
    }
}
