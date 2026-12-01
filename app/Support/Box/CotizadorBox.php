<?php

namespace App\Support\Box;

use App\Models\BoxTarifa;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX: lo que cuesta traer un paquete. Tarifa en USD por kg cobrable; el cobro y la factura
 * son en Bs con el tipo de cambio de VENTA vigente (el del día o, si no se cargó, el último anterior).
 *
 * Peso cobrable: el real o el mayor entre real y volumétrico (largo × ancho × alto en cm / factor
 * volumétrico de la tarifa), nunca menos que el mínimo en kg de la tarifa, redondeado hacia arriba
 * al múltiplo de `redondeo_kg`. Importe: cobrable × USD/kg. Ej. con factor 5000: 0,8 kg y
 * 30 × 25 × 10 cm → volumétrico 1,5 kg → 1,5 kg × USD 30 = USD 45,00 → Bs 313,20 con venta 6,96.
 */
class CotizadorBox
{
    /** @return array{peso_real_kg: float, peso_volumetrico_kg: ?float, peso_cobrable_kg: float, usd_kg: float, importe_usd: float, tipo_cambio: ?float, importe_bs: ?float} */
    public static function cobrar(float $pesoKg, ?float $largo, ?float $ancho, ?float $alto, BoxTarifa $t, ?float $tc = null): array
    {
        $tc ??= self::tipoCambio();
        $factor = (float) $t->factor_volumetrico ?: 6000;
        $vol = $largo && $ancho && $alto ? round($largo * $ancho * $alto / $factor, 3) : null;
        $base = max((float) $t->minimo_kg, $t->cobrable === 'MAYOR_REAL_VOL' ? max($pesoKg, (float) $vol) : $pesoKg);
        $r = (float) $t->redondeo_kg;
        $cobrable = $r > 0 ? round(ceil(round($base / $r, 6)) * $r, 2) : round($base, 2);
        $usd = round($cobrable * (float) $t->usd_kg, 2);

        return [
            'peso_real_kg' => round($pesoKg, 3), 'peso_volumetrico_kg' => $vol, 'peso_cobrable_kg' => $cobrable, 'usd_kg' => (float) $t->usd_kg,
            'importe_usd' => $usd, 'tipo_cambio' => $tc, 'importe_bs' => $tc ? round($usd * $tc, 2) : null,
        ];
    }

    /** Tipo de cambio de venta vigente (USD → Bs): el de hoy en Bolivia o el último cargado antes. */
    public static function tipoCambio(?string $fecha = null): ?float
    {
        $fecha ??= self::hoy();
        $v = DB::table('tipo_cambio')->where('fecha', '<=', $fecha)->orderByDesc('fecha')->value('venta');

        return $v !== null ? (float) $v : null;
    }

    public static function hoy(): string
    {
        return now()->setTimezone('America/La_Paz')->toDateString();
    }

    /** La tarifa predeterminada (o, si no hay, la activa más barata). */
    public static function tarifaPorDefecto(): ?BoxTarifa
    {
        return BoxTarifa::where('activa', true)->orderByDesc('predeterminada')->orderBy('usd_kg')->first();
    }

    public static function exigirTipoCambio(): float
    {
        return self::tipoCambio() ?? throw ValidationException::withMessages(['tipo_cambio' => 'Cargá el tipo de cambio del día (Tarifas y tipo de cambio).']);
    }
}
