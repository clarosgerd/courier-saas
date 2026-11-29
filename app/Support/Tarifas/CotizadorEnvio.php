<?php

namespace App\Support\Tarifas;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Support\Seguros\SeguroResolver;

/**
 * Precio de un envío antes de crearlo (flete + recargos + seguro), con el mismo motor que la guía
 * real (`TarifaResolver`). Lo usan el mostrador (ADM-20) y el cotizador del cliente (StageCLI CLI-04).
 */
class CotizadorEnvio
{
    public function __construct(
        private TarifaResolver $tarifas = new TarifaResolver,
        private SeguroResolver $seguros = new SeguroResolver,
    ) {}

    /**
     * @param  array{
     *     cliente: ?Cliente, servicio: Servicio, ciudad_origen_id: int, ciudad_destino_id: int,
     *     sucursal_origen?: ?Branch, direccion_entrega_id?: ?int, punto_entrega?: ?string,
     *     piezas: list<array<string, mixed>>, modalidad_pago?: ?string, monto_cod?: float|int|null,
     *     seguro?: array{categoria: string, valor_asegurado: float|int|string}|null,
     * }  $e  `punto_entrega` en EWKT (`SRID=4326;POINT(lng lat)`).
     * @return array{tiene_tarifa: bool, flete: float, recargos: list<array{concepto: string, importe: float}>, importe_recargos: float, seguro: float, total: float, cantidad_piezas: int, peso_real_kg: float, peso_volumetrico_kg: ?float, peso_tarifable_kg: ?float, monto_cod: float}
     */
    public function cotizar(array $e): array
    {
        $guia = new Guia([
            'cliente_id' => $e['cliente']?->id, 'servicio_id' => $e['servicio']->id,
            'ciudad_origen_id' => $e['ciudad_origen_id'], 'ciudad_destino_id' => $e['ciudad_destino_id'],
            'sucursal_origen_id' => $e['sucursal_origen']?->id ?? null,
            'modalidad_pago' => $e['modalidad_pago'] ?? 'PREPAGO', 'monto_cod' => $e['monto_cod'] ?? 0,
            // Para el recargo "zona extendida": dónde se entrega (dirección registrada o punto).
            'direccion_entrega_id' => $e['direccion_entrega_id'] ?? null,
            'punto_entrega' => $e['punto_entrega'] ?? null,
        ]);
        $guia->setRelation('piezas', collect(CreateGuiaAction::piezasDe(['piezas' => $e['piezas']]))->map(fn (array $p) => new Pieza($p)));
        $guia->setRelation('cliente', $e['cliente']);
        $guia->setRelation('servicio', $e['servicio']);
        if (! empty($e['sucursal_origen'])) {
            $guia->setRelation('sucursalOrigen', $e['sucursal_origen']); // tarifarios por distancia
        }

        $calculo = $this->tarifas->resolve($guia);
        $seguro = ! empty($e['seguro']) ? $this->seguros->calcularPrima($e['seguro']['categoria'], (float) $e['seguro']['valor_asegurado'])['prima'] : 0.0;

        return [
            'tiene_tarifa' => $calculo['flete'] > 0,
            'flete' => $calculo['flete'],
            'recargos' => $calculo['detalle_recargos'],
            'importe_recargos' => $calculo['recargos'],
            'seguro' => $seguro,
            'total' => round($calculo['flete'] + $calculo['recargos'] + $seguro, 2),
            'cantidad_piezas' => $guia->piezas->count(),
            'peso_real_kg' => round((float) $guia->piezas->sum('peso_kg'), 2),
            'peso_volumetrico_kg' => $calculo['peso_volumetrico_kg'],
            'peso_tarifable_kg' => $calculo['peso_tarifable_kg'],
            'monto_cod' => (float) ($e['monto_cod'] ?? 0),
            /** null, o el aviso si una pieza pasa el tope del servicio ("Más de 70 kg: elige el servicio Carga"). */
            'excede_peso' => self::excedePeso($e['servicio'], $guia->piezas->pluck('peso_kg')->all(), $e['cliente'] ?? null),
        ];
    }

    /** Si alguna pieza pasa el tope por pieza del servicio: el aviso, con un servicio que sí la lleva. */
    public static function excedePeso(Servicio $s, array $pesos, ?Cliente $cliente): ?string
    {
        $max = $s->peso_max_pieza_kg !== null ? (float) $s->peso_max_pieza_kg : null;
        $mayor = (float) (collect($pesos)->filter()->max() ?? 0);
        if ($max === null || $mayor <= $max) {
            return null;
        }
        $otro = Servicio::where('activo', true)->where('visible_cliente', true)->whereKeyNot($s->id)
            ->when($cliente, fn ($q) => $q->whereIn('id', Servicio::paraCliente($cliente)->select('id')))
            ->where(fn ($q) => $q->whereNull('peso_max_pieza_kg')->orWhere('peso_max_pieza_kg', '>=', $mayor))
            ->orderByRaw('peso_max_pieza_kg is null')->orderBy('peso_max_pieza_kg')->value('nombre');
        $kg = rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.');

        return "Más de {$kg} kg".($otro ? ": elige el servicio {$otro}" : ': ninguno de tus servicios lleva piezas de ese peso').'.';
    }
}
