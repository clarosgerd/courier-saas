<?php

namespace App\Listeners;

use App\Events\ShipmentStatusChanged;
use App\Models\NotificationLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * T62 del plan -- webhook saliente al comercio dueño de la guía, si configuró
 * uno (`users.webhook_url`). Cierra un canal que notification_logs (T20) ya
 * tenía en su esquema literal del charter pero nunca usaba: hasta T62 no
 * existía ningún destinatario externo real al que mandarle un webhook.
 */
class NotifyMerchantWebhook implements ShouldQueue
{
    public function handle(ShipmentStatusChanged $event): void
    {
        $merchant = $event->shipment->merchant;

        if (! $merchant?->webhook_url) {
            return;
        }

        $payload = [
            'event' => 'shipment.status_updated',
            'tracking_number' => $event->shipment->tracking_number,
            'status' => $event->shipment->status,
            'previous_status' => $event->previousStatus,
        ];

        try {
            $response = Http::timeout(10)
                ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                ->post($merchant->webhook_url, $payload);

            NotificationLog::create([
                'shipment_id' => $event->shipment->id,
                'channel' => 'webhook',
                'recipient' => $merchant->webhook_url,
                'status' => $response->successful() ? 'sent' : 'failed',
                'error_message' => $response->successful() ? null : "HTTP {$response->status()}",
            ]);
        } catch (Throwable $e) {
            NotificationLog::create([
                'shipment_id' => $event->shipment->id,
                'channel' => 'webhook',
                'recipient' => $merchant->webhook_url,
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }
}
