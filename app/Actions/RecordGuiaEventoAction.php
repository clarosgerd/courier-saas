<?php

namespace App\Actions;

use App\Events\GuiaCourierAssigned;
use App\Events\GuiaStatusChanged;
use App\Models\Guia;
use App\Models\Pago;
use App\Support\Jornadas\ResuelveJornadaDelDia;
use Illuminate\Support\Facades\Auth;

/**
 * Fase 2b -- reemplaza RecordShipmentEventAction (T45). Un evento_tracking es
 * siempre un INSERT nuevo (la tabla es inmutable, ver fase 2) -- a diferencia
 * de shipment_events, nunca hay que "decidir" si crear uno o no: siempre se
 * crea, y el trigger de Postgres ya actualiza pieza.estado solo. guia.estado
 * SÍ se actualiza a mano acá (la guía no tiene su propio trigger -- hoy una
 * guía tiene 1 sola pieza, así que refleja 1 a 1; si en el futuro una guía
 * tiene varias piezas con estados distintos, esto hay que revisarlo --
 * "el estado de la guía se deriva del estado de sus piezas", sección 5 del
 * documento guía).
 *
 * Diseño nuevo de esta sesión (base del "cierre de mensajero" sobre
 * `pago`+`jornada`, ver `DeclararArqueoAction`): cuando una guía COD llega
 * a ENT, el mensajero tiene la plata en la mano en ese momento -- acá es
 * donde se crea el `pago` real (`concepto='COD'`), no en un paso aparte.
 * `Settlement`/`SettlementController` (T22) sigue activo en paralelo, sin
 * tocarse -- esto no lo reemplaza, es la base de un reemplazo futuro.
 */
class RecordGuiaEventoAction
{
    public function __construct(
        private ResuelveJornadaDelDia $jornadas = new ResuelveJornadaDelDia,
    ) {}

    /**
     * @param  array{estado: string, note?: ?string, pod_photo_url?: ?string, signature_url?: ?string, lat?: ?float, lng?: ?float}  $data
     */
    public function handle(Guia $guia, array $data): Guia
    {
        $pieza = $guia->piezas()->first();
        $estadoAnterior = $guia->estado;

        $referencia = array_filter([
            'pod_photo_url' => $data['pod_photo_url'] ?? null,
            'signature_url' => $data['signature_url'] ?? null,
        ]);

        $guia->eventos()->create([
            'pieza_id' => $pieza->id,
            'estado' => $data['estado'],
            'ocurrido_en' => now(),
            'user_id' => Auth::id(),
            'descripcion' => $data['note'] ?? null,
            'referencia' => $referencia ?: null,
            'punto' => (isset($data['lat'], $data['lng'])) ? [$data['lng'], $data['lat']] : null,
        ]);

        // entregada_en lo pone Guia::booted() (invariante, vale sin importar quién llame al update()).
        $cambios = ['estado' => $data['estado']];
        if ($data['estado'] === 'NEN') {
            $cambios['intentos_entrega'] = $guia->intentos_entrega + 1;
        }
        $guia->update($cambios);

        // Sin un Auth::id() real no hay a quién atribuirle la jornada/el pago
        // (jornada.user_id no admite null) -- pasa cuando algo llama a este
        // Action directo, sin pasar por el request autenticado real (bug real
        // encontrado con la suite completa: MerchantApiTest hace exactamente eso
        // para armar sus fixtures).
        if ($data['estado'] === 'ENT' && $guia->modalidad_pago === 'COD' && $guia->monto_cod > 0 && Auth::id()) {
            $jornada = $this->jornadas->paraCourier(Auth::id(), $guia->sucursal_destino_id);
            Pago::firstOrCreate(
                ['guia_id' => $guia->id, 'concepto' => 'COD'],
                ['medio' => 'EFECTIVO', 'importe' => $guia->monto_cod, 'estado' => 'CONFIRMADO', 'cobrado_por' => Auth::id(), 'jornada_id' => $jornada->id, 'sucursal_id' => $jornada->sucursal_id, 'pagado_en' => now()],
            );
        }

        if ($estadoAnterior !== $data['estado']) {
            GuiaStatusChanged::dispatch($guia->fresh(), $estadoAnterior);
        }

        return $guia->fresh();
    }

    /** Separado de handle() -- asignar mensajero no es, en sí, un evento de tracking. */
    public function asignarCourier(Guia $guia, int $courierId): Guia
    {
        $guia->update(['courier_id' => $courierId]);
        GuiaCourierAssigned::dispatch($guia->fresh());

        return $guia->fresh();
    }
}
