<?php

namespace App\Listeners;

use App\Events\GuiaStatusChanged;
use App\Models\NotificationLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fase 2b -- reemplaza al NotifyMerchantWebhook original (T62): el comercio
 * ahora es `guia.cliente` en vez de `shipment.merchant`; el webhook_url sigue
 * viviendo en `users` (vía `cliente.user`), no se migró a `cliente` porque es
 * configuración de integración, no un dato del remitente.
 */
class NotifyMerchantWebhook implements ShouldQueue
{
    public function handle(GuiaStatusChanged $event): void
    {
        $webhookUrl = $event->guia->cliente->user?->webhook_url;

        if (! $webhookUrl) {
            return;
        }

        $payload = [
            'event' => 'guia.status_updated',
            'numero' => $event->guia->numero,
            'estado' => $event->guia->estado,
            'estado_anterior' => $event->estadoAnterior,
        ];

        try {
            $response = Http::timeout(10)
                ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                ->post($webhookUrl, $payload);

            NotificationLog::create([
                'guia_id' => $event->guia->id,
                'channel' => 'webhook',
                'recipient' => $webhookUrl,
                'status' => $response->successful() ? 'sent' : 'failed',
                'error_message' => $response->successful() ? null : "HTTP {$response->status()}",
            ]);
        } catch (Throwable $e) {
            NotificationLog::create([
                'guia_id' => $event->guia->id,
                'channel' => 'webhook',
                'recipient' => $webhookUrl,
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }
}
