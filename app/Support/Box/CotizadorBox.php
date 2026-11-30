<?php

namespace App\Support\Box;

use App\Models\BoxTarifa;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX: lo que cuesta traer un paquete. Tarifa en USD por kg cobrable; el cobro y la factura
 * son en Bs con el tipo de cambio vigente (el del día o, si no se cargó, el último anterior).
 *
 * Peso cobrable: el real o el mayor entre real y volumétrico (largo × ancho × alto en cm /
 * `box.factor_volumetrico`), redondeado hacia arriba al múltiplo de `redondeo_kg` de la tarifa.
 * Importe: cobrable × USD/kg, con el mínimo de la tarifa. Ej.: 0,8 kg y 30 × 25 × 10 cm →
 * volumétrico 1,5 kg → 1,5 kg × USD 30 = USD 45,00 → Bs 313,20 con TC 6,96.
 */
class CotizadorBox
{
    /** @return array{peso_real_kg: float, peso_volumetrico_kg: ?float, peso_cobrable_kg: float, usd_kg: float, importe_usd: float, tipo_cambio: ?float, importe_bs: ?float} */
    public static function cobrar(float $pesoKg, ?float $largo, ?float $ancho, ?float $alto, BoxTarifa $t, ?float $tc = null): array
    {
        $tc ??= self::tipoCambio();
        $vol = $largo && $ancho && $alto ? round($largo * $ancho * $alto / (int) ParametrosEmpresa::valor('box', 'factor_volumetrico'), 3) : null;
        $base = $t->cobrable === 'MAYOR_REAL_VOL' ? max($pesoKg, (float) $vol) : $pesoKg;
        $r = (float) $t->redondeo_kg;
        $cobrable = $r > 0 ? round(ceil(round($base / $r, 6)) * $r, 2) : round($base, 2);
        $usd = round(max((float) $t->minimo_usd, $cobrable * (float) $t->usd_kg), 2);

        return [
            'peso_real_kg' => round($pesoKg, 3), 'peso_volumetrico_kg' => $vol, 'peso_cobrable_kg' => $cobrable, 'usd_kg' => (float) $t->usd_kg,
            'importe_usd' => $usd, 'tipo_cambio' => $tc, 'importe_bs' => $tc ? round($usd * $tc, 2) : null,
        ];
    }

    /** Tipo de cambio vigente (USD → Bs): el de hoy en Bolivia o el último cargado antes. */
    public static function tipoCambio(?string $fecha = null): ?float
    {
        $fecha ??= now()->setTimezone('America/La_Paz')->toDateString();
        $v = DB::table('tipo_cambio')->where('fecha', '<=', $fecha)->orderByDesc('fecha')->value('usd_bs');

        return $v !== null ? (float) $v : null;
    }

    public static function exigirTipoCambio(): float
    {
        return self::tipoCambio() ?? throw ValidationException::withMessages(['tipo_cambio' => 'Cargá el tipo de cambio del día (Tarifas y cambio).']);
    }
}
