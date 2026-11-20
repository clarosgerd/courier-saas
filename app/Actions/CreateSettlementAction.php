<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\Settlement;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza el CreateSettlementAction original (T22): cierre de COD por
 * mensajero. Junta las guías COD entregadas en el periodo que todavía no
 * están en ninguna liquidación, suma lo recaudado, y las marca como
 * liquidadas.
 */
class CreateSettlementAction
{
    /**
     * @param  array{courier_id: int, period_start: string, period_end: string}  $data
     */
    public function handle(array $data): Settlement
    {
        $guias = Guia::query()
            ->where('courier_id', $data['courier_id'])
            ->where('modalidad_pago', 'COD')
            ->where('estado', 'ENT')
            ->whereNull('settlement_id')
            ->whereBetween('entregada_en', [$data['period_start'], $data['period_end']])
            ->get();

        if ($guias->isEmpty()) {
            throw ValidationException::withMessages([
                'courier_id' => ['No hay guías COD entregadas y sin liquidar para este mensajero en el período.'],
            ]);
        }

        $settlement = Settlement::create([
            'courier_id' => $data['courier_id'],
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'shipments_count' => $guias->count(),
            'total_collected' => $guias->sum('monto_cod'),
        ]);

        // Una por una (no un UPDATE masivo) para que activitylog (T07) audite el
        // cambio de settlement_id en cada guía -- mismo criterio que DispatchManifestAction.
        $guias->each(fn (Guia $guia) => $guia->update(['settlement_id' => $settlement->id]));

        return $settlement;
    }
}
