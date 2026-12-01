<?php

namespace App\Support\Box;

use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * StageBOX · tablero (los indicadores del encabezado del Figma).
 *
 * En Miami (y cuántos llegaron hoy), en tránsito (embarques que salieron y sus paquetes), por
 * cobrar (paquetes en Bolivia sin pagar, en USD y en Bs con la venta del día), sin identificar (y
 * cuántos son urgentes), prealertas pendientes y el aviso si hoy no se cargó el tipo de cambio.
 */
class TableroBox
{
    public const EN_TRANSITO = ['EN_TRANSITO', 'EN_ADUANA', 'LIBERADO'];

    public function indicadores(?int $sucursalId): array
    {
        $hoy = now()->setTimezone('America/La_Paz')->startOfDay()->utc()->format('Y-m-d H:i:s');
        $miami = BoxPaquete::where('estado', 'EN_MIAMI')->when($sucursalId, fn ($q, $s) => $q->where('sucursal_id', $s));
        $embarques = BoxEmbarque::whereIn('estado', self::EN_TRANSITO);
        $porCobrar = BoxPaquete::whereIn('estado', ['LISTO', 'EN_REPARTO', 'EN_CAMINO'])
            ->when($sucursalId, fn ($q, $s) => $q->whereHas('guia', fn ($g) => $g->where('sucursal_destino_id', $s)->orWhere('sucursal_origen_id', $s)))
            ->whereNotExists(fn ($q) => $q->from('pago')->whereColumn('pago.guia_id', 'box_paquete.guia_id')->where('pago.concepto', 'FLETE')->where('pago.estado', 'CONFIRMADO'));
        $usd = round((float) (clone $porCobrar)->sum('importe_usd'), 2);
        $tc = CotizadorBox::tipoCambio();
        $urgente = (int) ParametrosEmpresa::valor('box', 'dias_urgente_sin_identificar');
        $sin = BoxPaquete::where('estado', 'SIN_IDENTIFICAR')->when($sucursalId, fn ($q, $s) => $q->where('sucursal_id', $s));
        $limite = now()->setTimezone('America/La_Paz')->startOfDay()->subDays($urgente - 1)->utc()->format('Y-m-d H:i:s');

        return [
            'en_miami' => ['paquetes' => (clone $miami)->count(), 'hoy' => (clone $miami)->where('recibido_en', '>=', $hoy)->count(),
                'peso_kg' => round((float) (clone $miami)->sum('peso_kg'), 2)],
            'en_transito' => ['embarques' => (clone $embarques)->count(),
                'paquetes' => BoxPaquete::whereIn('embarque_id', (clone $embarques)->select('id'))->count()],
            'por_cobrar' => ['paquetes' => (clone $porCobrar)->count(), 'usd' => $usd, 'tipo_cambio' => $tc, 'bs' => $tc ? round($usd * $tc, 2) : null],
            'sin_identificar' => ['paquetes' => (clone $sin)->count(), 'urgentes' => (clone $sin)->where('recibido_en', '<', $limite)->count()],
            'prealertas_pendientes' => DB::table('prealerta')->where('estado', 'PENDIENTE')->count(),
            /** Falso: mostrar el aviso "Hoy no se cargó el tipo de cambio". */
            'tipo_cambio_hoy' => DB::table('tipo_cambio')->where('fecha', CotizadorBox::hoy())->exists(),
        ];
    }
}
