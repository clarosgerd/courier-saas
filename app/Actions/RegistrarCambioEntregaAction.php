<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\SolicitudCambioEntrega;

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

        return $cambio->refresh();
    }
}
