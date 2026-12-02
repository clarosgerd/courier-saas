<?php

namespace App\Jobs;

use App\Models\Notificacion;
use App\Support\Sms\SmsSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envía una notificación por SMS (canal SMS): el texto ya está en `contenido`. */
class EnviarSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(public int $notificacionId) {}

    public function handle(SmsSender $sender): void
    {
        $n = Notificacion::find($this->notificacionId);
        if (! $n || $n->estado !== 'PENDIENTE' || $n->canal !== 'SMS') {
            return;
        }
        try {
            $envio = $sender->enviar($n->destino, (string) $n->contenido);
        } catch (\Throwable $e) {
            $n->update(['estado' => 'FALLIDA', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            report($e);

            return;
        }
        $n->update($envio->ok ? ['estado' => 'ENVIADA', 'enviada_en' => now(), 'error' => null, 'proveedor_id' => $envio->id]
            : ['estado' => 'FALLIDA', 'error' => mb_substr((string) $envio->error, 0, 1000)]);
    }
}
