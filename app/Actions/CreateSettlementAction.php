<?php

namespace App\Actions;

use App\Models\Settlement;
use App\Models\Shipment;
use Illuminate\Validation\ValidationException;

/**
 * T22 del plan: cierre de COD por mensajero. Junta las guias COD entregadas en
 * el periodo que todavia no estan en ninguna liquidacion, suma lo recaudado, y
 * las marca como liquidadas. "Pago a comercios" (lo que le corresponde al
 * comercio remitente, descontado el flete) sigue fuera de este alcance -- el
 * comercio ya existe como `user` real (T62, retrofit sobre merchant_code de
 * T17), pero falta la Action que calcule y cree el Settlement tipo
 * 'merchant_payout' (columna lista desde T05, sin lógica todavía).
 */
class CreateSettlementAction
{
    /**
     * @param  array{courier_id: int, period_start: string, period_end: string}  $data
     */
    public function handle(array $data): Settlement
    {
        $shipments = Shipment::query()
            ->where('courier_id', $data['courier_id'])
            ->where('payment_type', 'cod')
            ->where('status', 'delivered')
            ->whereNull('settlement_id')
            ->whereBetween('delivered_at', [$data['period_start'], $data['period_end']])
            ->get();

        if ($shipments->isEmpty()) {
            throw ValidationException::withMessages([
                'courier_id' => ['No hay guías COD entregadas y sin liquidar para este mensajero en el período.'],
            ]);
        }

        $settlement = Settlement::create([
            'courier_id' => $data['courier_id'],
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'shipments_count' => $shipments->count(),
            'total_collected' => $shipments->sum('cod_amount'),
        ]);

        // Una por una (no un UPDATE masivo) para que activitylog (T07) audite el
        // cambio de settlement_id en cada guia -- mismo criterio que
        // DispatchManifestAction.
        $shipments->each(fn (Shipment $shipment) => $shipment->update(['settlement_id' => $settlement->id]));

        return $settlement;
    }
}
