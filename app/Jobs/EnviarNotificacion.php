<?php

namespace App\Jobs;

use App\Models\MetaMensaje;
use App\Models\Notificacion;
use App\Support\WhatsApp\MetaWhatsAppSender;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * ADM-15 -- manda una notificación ya registrada por WhatsApp (plantilla aprobada de Meta) y deja
 * el resultado en `notificacion`: ENVIADA (con el wamid de Meta en `proveedor_id`), o FALLIDA con el
 * error. ENTREGADA/LEIDA y los clics los completa el webhook de Meta (ProcesarWebhookMeta), que
 * encuentra la empresa del mensaje por la tabla central `meta_mensajes`.
 */
class EnviarNotificacion implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param  list<string>  $parametros  valores de {{1}}, {{2}}… en orden */
    public function __construct(public int $notificacionId, public array $parametros = []) {}

    public function handle(WhatsAppSender $sender): void
    {
        $notificacion = Notificacion::with('plantilla')->find($this->notificacionId);
        if (! $notificacion || $notificacion->estado !== 'PENDIENTE' || ! $notificacion->plantilla) {
            return;
        }

        try {
            $envio = $sender->enviarPlantilla($notificacion->destino, $notificacion->plantilla->plantilla_ext, $this->parametros);
        } catch (\Throwable $e) {
            $notificacion->update(['estado' => 'FALLIDA', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            report($e);

            return;
        }
        if (! $envio->ok) {
            $notificacion->update(['estado' => 'FALLIDA', 'error' => mb_substr((string) $envio->error, 0, 1000)]);

            return;
        }

        $notificacion->update(['estado' => 'ENVIADA', 'enviada_en' => now(), 'error' => null, 'proveedor_id' => $envio->id]);
        if ($envio->id && tenancy()->initialized) {
            MetaMensaje::updateOrCreate(['wamid' => $envio->id], [
                'tenant_id' => tenant('id'), 'notificacion_id' => $notificacion->id,
                // Como lo escribe Meta (E.164 sin "+"): así se reconoce al que responde con texto suelto.
                'telefono' => MetaWhatsAppSender::normalizarCelular($notificacion->destino),
            ]);
        }
    }
}
