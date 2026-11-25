<?php

namespace App\Jobs;

use App\Models\MensajeEntrante;
use App\Models\MetaMensaje;
use App\Models\Notificacion;
use App\Models\PlantillaNotificacion;
use App\Models\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * ADM-15 · Webhook de Meta (WhatsApp Cloud API): procesa un aviso ya verificado (firma) por
 * `MetaWebhookController`. Tres clases de cambios:
 *
 * - `statuses` (field messages): sent / delivered / read / failed de lo que mandamos → la
 *   notificación de la empresa dueña del wamid (tabla central `meta_mensajes`). Los estados nunca
 *   retroceden (Meta puede avisar "read" antes que "delivered" o repetir avisos).
 * - `messages` (field messages): lo que escribe el destinatario → `mensaje_entrante` de la empresa.
 *   Botón de una plantilla: la empresa sale del wamid citado (`context.id`) y suma un clic a la
 *   notificación; texto suelto: la empresa que le escribió último a ese número (30 días).
 * - `message_template_status_update`: aprobación de una plantilla en Meta → `estado_meta` de las
 *   plantillas con ese nombre en todas las empresas (las plantillas son del número de la plataforma).
 */
class ProcesarWebhookMeta implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    private const RANGO = ['PENDIENTE' => 0, 'ENVIADA' => 1, 'ENTREGADA' => 2, 'LEIDA' => 3];

    private const ESTADOS = ['sent' => 'ENVIADA', 'delivered' => 'ENTREGADA', 'read' => 'LEIDA', 'failed' => 'FALLIDA'];

    private const PLANTILLA = ['APPROVED' => 'APROBADA', 'REJECTED' => 'RECHAZADA', 'PENDING' => 'PENDIENTE', 'DISABLED' => 'RECHAZADA', 'PAUSED' => 'RECHAZADA'];

    public function __construct(public array $payload) {}

    public function handle(): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $cambio) {
                $valor = $cambio['value'] ?? [];
                match ($cambio['field'] ?? null) {
                    'messages' => $this->mensajes($valor),
                    'message_template_status_update' => $this->plantilla($valor),
                    default => null,
                };
            }
        }
    }

    private function mensajes(array $valor): void
    {
        foreach ($valor['statuses'] ?? [] as $s) {
            $this->estado($s);
        }
        foreach ($valor['messages'] ?? [] as $m) {
            $this->entrante($m);
        }
    }

    private function estado(array $s): void
    {
        $nuevo = self::ESTADOS[$s['status'] ?? ''] ?? null;
        $ruta = $nuevo ? MetaMensaje::find($s['id'] ?? '') : null;
        if (! $ruta || ! $ruta->notificacion_id) {
            return;
        }
        $cuando = isset($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp'], config('app.timezone')) : now();

        $this->enEmpresa($ruta->tenant_id, function () use ($ruta, $nuevo, $cuando, $s) {
            $n = Notificacion::find($ruta->notificacion_id);
            if (! $n) {
                return;
            }
            if ($nuevo === 'FALLIDA') {
                // Un fallo después de entregada no la deshace (Meta no lo manda, pero por las dudas).
                if ((self::RANGO[$n->estado] ?? 0) < self::RANGO['ENTREGADA']) {
                    $error = collect($s['errors'] ?? [])->map(fn ($e) => trim(($e['code'] ?? '').' '.($e['title'] ?? $e['message'] ?? '')))->implode('; ');
                    $n->update(['estado' => 'FALLIDA', 'error' => mb_substr($error ?: 'Meta informó que el mensaje falló.', 0, 1000)]);
                }

                return;
            }
            $cambios = [];
            if ((self::RANGO[$nuevo] ?? 0) > (self::RANGO[$n->estado] ?? -1) && $n->estado !== 'FALLIDA') {
                $cambios['estado'] = $nuevo;
            }
            // Leído implica entregado; si "delivered" llega después con una hora anterior, gana la más
            // temprana (horas "de reloj": se comparan sin convertir de zona, ver Reporte::fecha).
            $entregada = $n->entregada_en?->format('Y-m-d H:i:s');
            if (in_array($nuevo, ['ENTREGADA', 'LEIDA'], true) && (! $entregada || $cuando->format('Y-m-d H:i:s') < $entregada)) {
                $cambios['entregada_en'] = $cuando;
            }
            if ($nuevo === 'LEIDA' && ! $n->leida_en) {
                $cambios['leida_en'] = $cuando;
            }
            if ($cambios) {
                $n->update($cambios);
            }
        });
    }

    private function entrante(array $m): void
    {
        $citado = $m['context']['id'] ?? null;
        $telefono = preg_replace('/\D/', '', (string) ($m['from'] ?? ''));
        $ruta = ($citado ? MetaMensaje::find($citado) : null)
            ?? MetaMensaje::where('telefono', $telefono)->where('created_at', '>=', now()->subDays(30))->latest('created_at')->first();
        if (! $ruta) {
            Log::info('Webhook Meta: mensaje entrante sin empresa (nadie le escribió a ese número).', ['from' => $telefono, 'id' => $m['id'] ?? null]);

            return;
        }

        [$tipo, $contenido] = match ($m['type'] ?? '') {
            'button' => ['BOTON', $m['button']['text'] ?? $m['button']['payload'] ?? null],
            'interactive' => ['BOTON', $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? null],
            'text' => ['TEXTO', $m['text']['body'] ?? null],
            'audio', 'voice' => ['AUDIO', $m['audio']['id'] ?? $m['voice']['id'] ?? null],
            'location' => ['UBICACION', isset($m['location']) ? ($m['location']['latitude'] ?? '').','.($m['location']['longitude'] ?? '') : null],
            'image' => ['IMAGEN', $m['image']['caption'] ?? $m['image']['id'] ?? null],
            default => [null, null],
        };
        if (! $tipo) {
            return;
        }

        $this->enEmpresa($ruta->tenant_id, function () use ($m, $ruta, $citado, $tipo, $contenido, $telefono) {
            // Solo se liga a la notificación si responde a ella (botón o mensaje citado).
            $notificacion = $citado && $ruta->notificacion_id ? Notificacion::find($ruta->notificacion_id) : null;
            $mensaje = MensajeEntrante::firstOrCreate(['proveedor_id' => $m['id'] ?? null], [
                'canal' => 'WHATSAPP', 'celular' => mb_substr($telefono, 0, 20), 'guia_id' => $notificacion?->guia_id,
                'notificacion_id' => $notificacion?->id, 'tipo' => $tipo, 'contenido' => $contenido, 'payload' => $m,
                'recibido_en' => isset($m['timestamp']) ? Carbon::createFromTimestamp((int) $m['timestamp'], config('app.timezone')) : now(),
            ]);
            if ($mensaje->wasRecentlyCreated && $tipo === 'BOTON' && $notificacion) {
                $notificacion->increment('clics');
            }
        });
    }

    private function plantilla(array $valor): void
    {
        $nombre = $valor['message_template_name'] ?? null;
        $estado = self::PLANTILLA[$valor['event'] ?? ''] ?? null;
        if (! $nombre || ! $estado) {
            return;
        }
        Tenant::query()->each(fn (Tenant $t) => $t->run(fn () => PlantillaNotificacion::where('plantilla_ext', $nombre)->update(['estado_meta' => $estado])));
    }

    private function enEmpresa(string $tenantId, callable $fn): void
    {
        $tenant = Tenant::find($tenantId);
        if ($tenant) {
            $tenant->run($fn);
        }
    }
}
