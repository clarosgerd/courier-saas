<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\SolicitudCambioEntrega;
use App\Support\Cli\NotificadorRemitente;
use App\Support\Log\CambiosDestinatario;
use App\Support\Notificaciones\NotificadorGuia;

/**
 * Wiring de aplicación de la fase 8 (autogestión del destinatario) --
 * `fn_valida_cambio_destinatario()` ya existía desde esa fase, sin que nada
 * la llamara. Compartida por el autoservicio público (solo FECHA/
 * INSTRUCCION, sin OTP real todavía -- ver `DestinatarioController`) y por
 * el registro manual de un agente (canal CALLCENTER, cualquier tipo -- ver
 * `GuiaController::registrarCambioEntrega()`).
 *
 * `->refresh()` es obligatorio: `tg_valida_cambio_destinatario` (BEFORE
 * INSERT) puede reescribir `estado` (a PENDIENTE_APROBACION/PENDIENTE_PAGO
 * según el caso) y Eloquent nunca vuelve a leer la fila después del INSERT
 * (mismo bug ya documentado en `SolicitudCambioEntrega`, fase 8).
 */
class RegistrarCambioEntregaAction
{
    public function handle(Guia $guia, array $data, string $canal): SolicitudCambioEntrega
    {
        $cambio = SolicitudCambioEntrega::create([...$data, 'guia_id' => $guia->id, 'canal' => $canal]);
        $cambio->refresh(); // el trigger decide el estado (APLICADA / PENDIENTE_APROBACION / PENDIENTE_PAGO)
        // StageLOG · LOG-13: un cambio aplicado se lleva a la guía (dirección o retiro en sucursal).
        app(CambiosDestinatario::class)->aplicar($cambio);

        // ADM-15: avisar al destinatario si hay plantilla aprobada para el evento.
        $evento = ['APLICADA' => 'CAMBIO_CONFIRMADO', 'PENDIENTE_APROBACION' => 'CAMBIO_PENDIENTE'][$cambio->estado] ?? null;
        if ($evento) {
            (new NotificadorGuia)->notificar($guia->fresh(), $evento);
        }
        // StageCLI: y al remitente, si lo pidió en sus notificaciones.
        (new NotificadorRemitente)->notificar($guia->fresh(), 'CAMBIO_DESTINATARIO');

        return $cambio;
    }
}
