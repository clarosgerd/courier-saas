<?php

namespace App\Support\Air;

use App\Models\Guia;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageAIR · AIR-07 Almacenaje en el aeropuerto de destino, por kg y por día.
 *
 * Corre desde que la AWB quedó recibida en el aeropuerto de destino (su primer evento ALD). Días en
 * almacén = días calendario de Bolivia contando el de llegada (llega y retira el mismo día = 1).
 * Los primeros `aereo.almacenaje_dias_gratis` no se cobran; cada día siguiente cuesta
 * `aereo.almacenaje_cargo_kg_dia` Bs por kg tarifable. Se cobra al entregar, junto con el flete si
 * era por cobrar, y va en la misma factura.
 */
class AlmacenajeAereo
{
    /** @return array{llegada: ?string, dias_en_almacen: int, dias_gratis: int, dias_cobrables: int, peso_tarifable_kg: float, cargo_kg_dia: float, cargo: float} */
    public static function calculo(Guia $g): array
    {
        $gratis = (int) ParametrosEmpresa::valor('aereo', 'almacenaje_dias_gratis');
        $tarifa = (float) ParametrosEmpresa::valor('aereo', 'almacenaje_cargo_kg_dia');
        $kg = (float) $g->peso_tarifable_kg;
        $llegada = DB::table('evento_tracking')->where('guia_id', $g->id)->where('estado', 'ALD')->where('sucursal_id', $g->sucursal_destino_id)
            ->selectRaw("to_char(min(ocurrido_en), 'YYYY-MM-DD HH24:MI:SS') as t")->value('t');
        if (! $llegada) {
            return ['llegada' => null, 'dias_en_almacen' => 0, 'dias_gratis' => $gratis, 'dias_cobrables' => 0, 'peso_tarifable_kg' => $kg, 'cargo_kg_dia' => $tarifa, 'cargo' => 0.0];
        }
        $desde = Carbon::parse($llegada, 'UTC')->setTimezone(VuelosAereos::ZONA)->startOfDay();
        $hasta = now()->setTimezone(VuelosAereos::ZONA)->startOfDay();
        $dias = (int) $desde->diffInDays($hasta) + 1;
        $cobrables = max(0, $dias - $gratis);

        return [
            'llegada' => Carbon::parse($llegada, 'UTC')->format('Y-m-d\TH:i:s\Z'), 'dias_en_almacen' => $dias, 'dias_gratis' => $gratis, 'dias_cobrables' => $cobrables,
            'peso_tarifable_kg' => $kg, 'cargo_kg_dia' => $tarifa, 'cargo' => round($cobrables * $kg * $tarifa, 2),
        ];
    }
}
