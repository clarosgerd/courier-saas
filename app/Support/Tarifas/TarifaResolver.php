<?php

namespace App\Support\Tarifas;

use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Recargo;
use App\Models\TarifaDistancia;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fase 3 del plan de migración a STAGE-CARGO -- reemplaza RateResolver/
 * RateStrategy (T17, congelado desde esta fase igual que `Shipment`): motor
 * de tarifas real sobre `tarifario`/`tarifa_rango`/`tarifa_distancia`/
 * `recargo` (sección 6.3 y 7 del .sql), usando `fn_peso_tarifable()` (función
 * real de Postgres, no reescrita en PHP).
 *
 * Resolución del tarifario (sección 6.3: "se aplica la tarifa especial del
 * cliente si la tiene"): `cliente.tarifario_id` es ese override -- si está
 * seteado, se usa sin importar servicio/tipo_cliente. Si no, se busca el
 * tarifario del servicio de la guía, primero el que coincide con el
 * `tipo_cliente` del cliente, y si no hay uno específico, el general
 * (`tipo_cliente_id IS NULL`).
 *
 * `calcularPorDistancia()` usa distancia en línea recta (PostGIS ST_Distance
 * entre el punto de la sucursal de origen y `guia.punto_entrega`) -- el
 * documento guía pide ruteo real por calles (OSRM/VROOM), pero eso es
 * infraestructura de ruteo aparte, fuera de alcance de este backend. Sin
 * ambos puntos, un tarifario por distancia simplemente no resuelve (null),
 * igual que "sin tarifa configurada" en el resto del motor.
 */
class TarifaResolver
{
    /** @return array{flete: float, recargos: float, peso_volumetrico_kg: ?float, peso_tarifable_kg: ?float, detalle_recargos: list<array{concepto: string, importe: float}>} */
    public function resolve(Guia $guia): array
    {
        $piezas = $guia->piezas;
        $factorVolumetrico = (float) ($guia->servicio?->factor_volumetrico ?? 5000);

        // Varias piezas: el peso tarifable de la guía es la suma del de cada pieza (cada una el mayor
        // entre su peso real y su volumétrico, `fn_peso_tarifable`); el volumétrico, la suma de las que
        // tienen medidas.
        $pesoTarifable = 0.0;
        $volumetricos = [];
        foreach ($piezas as $pieza) {
            $pesoTarifable += (float) DB::selectOne('select fn_peso_tarifable(?, ?, ?, ?, ?) as tarifable', [
                $pieza->peso_kg, $pieza->largo_cm, $pieza->ancho_cm, $pieza->alto_cm, $factorVolumetrico,
            ])->tarifable;
            if ($pieza->largo_cm && $pieza->ancho_cm && $pieza->alto_cm) {
                $volumetricos[] = ($pieza->largo_cm * $pieza->ancho_cm * $pieza->alto_cm) / $factorVolumetrico;
            }
        }
        $pesoTarifable = round($pesoTarifable, 2);
        $pesoVolumetrico = $volumetricos ? round(array_sum($volumetricos), 2) : null;

        $vacio = ['flete' => 0.0, 'recargos' => 0.0, 'peso_volumetrico_kg' => $pesoVolumetrico, 'peso_tarifable_kg' => $pesoTarifable, 'detalle_recargos' => []];

        $tarifario = $this->resolverTarifario($guia);
        if (! $tarifario) {
            return $vacio;
        }

        $flete = $tarifario->metodo === 'MATRIZ'
            ? $this->calcularPorMatriz($tarifario, $guia, $pesoTarifable)
            : $this->calcularPorDistancia($tarifario, $guia, $pesoTarifable);

        if ($flete === null) {
            return $vacio;
        }

        [$recargos, $detalle] = $this->calcularRecargos($guia, $piezas, $flete);

        return [
            'flete' => $flete, 'recargos' => $recargos,
            'peso_volumetrico_kg' => $pesoVolumetrico, 'peso_tarifable_kg' => $pesoTarifable,
            'detalle_recargos' => $detalle,
        ];
    }

    private function resolverTarifario(Guia $guia): ?Tarifario
    {
        if ($guia->cliente?->tarifario_id) {
            return Tarifario::vigente()->find($guia->cliente->tarifario_id);
        }

        if (! $guia->servicio_id) {
            return null;
        }

        return Tarifario::vigente()
            ->where('servicio_id', $guia->servicio_id)
            ->where(function ($q) use ($guia) {
                $q->whereNull('tipo_cliente_id');
                if ($guia->cliente?->tipo_cliente_id) {
                    $q->orWhere('tipo_cliente_id', $guia->cliente->tipo_cliente_id);
                }
            })
            ->orderByRaw('tipo_cliente_id IS NULL') // prioriza el tarifario específico del tipo_cliente sobre el general
            ->first();
    }

    private function calcularPorMatriz(Tarifario $tarifario, Guia $guia, float $pesoTarifable): ?float
    {
        return $this->fleteMatriz($tarifario, (int) $guia->ciudad_origen_id, (int) $guia->ciudad_destino_id, $pesoTarifable);
    }

    /**
     * Flete de un tarifario MATRIZ para una ruta y un peso ya tarifable -- público para el
     * simulador del editor de tarifarios (StageADMIN), que prueba un tarifario puntual (aunque
     * todavía no esté vigente) sin armar una guía.
     */
    public function fleteMatriz(Tarifario $tarifario, int $ciudadOrigenId, int $ciudadDestinoId, float $pesoTarifable): ?float
    {
        $rango = TarifaRango::where('tarifario_id', $tarifario->id)
            ->where('ciudad_origen_id', $ciudadOrigenId)
            ->where('ciudad_destino_id', $ciudadDestinoId)
            ->where('peso_desde', '<=', $pesoTarifable)
            ->where(fn ($q) => $q->whereNull('peso_hasta')->orWhere('peso_hasta', '>=', $pesoTarifable))
            // En la frontera (hasta 1 kg / desde 1 kg) gana el rango de abajo: "hasta" es inclusivo.
            ->orderBy('peso_desde')
            ->first();

        if (! $rango) {
            return null;
        }

        $kgAdicional = max(0, $pesoTarifable - (float) $rango->peso_desde);

        return round((float) $rango->importe_base + (float) $rango->importe_kg_adicional * $kgAdicional, 2);
    }

    private function calcularPorDistancia(Tarifario $tarifario, Guia $guia, float $pesoTarifable): ?float
    {
        $km = $this->distanciaKm($guia);
        if ($km === null) {
            return null;
        }

        return $this->fleteDistancia($tarifario, $km, $pesoTarifable);
    }

    /** Flete de un tarifario DISTANCIA para km ya calculados -- público por la misma razón que `fleteMatriz()`. */
    public function fleteDistancia(Tarifario $tarifario, float $km, float $pesoTarifable): ?float
    {
        $tramo = TarifaDistancia::where('tarifario_id', $tarifario->id)
            ->where('km_desde', '<=', $km)
            ->where(fn ($q) => $q->whereNull('km_hasta')->orWhere('km_hasta', '>=', $km))
            ->orderBy('km_desde')
            ->first();

        if (! $tramo) {
            return null;
        }

        $pesoFacturable = max($pesoTarifable, (float) $tramo->peso_minimo);

        return round((float) $tramo->importe_base + (float) $tramo->importe_km * $km + (float) $tramo->importe_kg * $pesoFacturable, 2);
    }

    private function distanciaKm(Guia $guia): ?float
    {
        $origen = $guia->sucursalOrigen?->location;
        $destino = $guia->punto_entrega;

        if (! $origen || ! $destino) {
            return null;
        }

        $fila = DB::selectOne('select ST_Distance(?, ?) / 1000 as km', [$origen, $destino]);

        return round((float) $fila->km, 2);
    }

    /**
     * DST-05: lo que cuesta de más llevar la guía a otra zona de reparto (p. ej. una zona extendida):
     * la diferencia de recargos entre la zona nueva y la actual, con el flete ya cobrado. Nunca negativo.
     */
    public function recargoPorCambioDeZona(Guia $guia, int $zonaNuevaId): float
    {
        $piezas = $guia->piezas()->get();
        $flete = (float) $guia->importe_flete;
        [$actual] = $this->calcularRecargos($guia, $piezas, $flete);
        $nueva = clone $guia;
        $nueva->zona_entrega_id = $zonaNuevaId;
        [$conZonaNueva] = $this->calcularRecargos($nueva, $piezas, $flete);

        return max(0.0, round($conZonaNueva - $actual, 2));
    }

    /** @return array{0: float, 1: list<array{concepto: string, importe: float}>} */
    private function calcularRecargos(Guia $guia, Collection $piezas, float $flete): array
    {
        $total = 0.0;
        $detalle = [];

        foreach (Recargo::where('activo', true)->get() as $recargo) {
            if (! $this->aplicaCondicion($recargo->condicion, $guia, $piezas)) {
                continue;
            }

            $base = ($recargo->condicion['sobre'] ?? null) === 'monto_cod' ? (float) $guia->monto_cod : $flete;
            $importe = $recargo->tipo === 'PORCENTAJE'
                ? round($base * $recargo->valorVigente() / 100, 2)
                : $recargo->valorVigente();
            $importe = max($importe, (float) $recargo->minimo);

            $total += $importe;
            $detalle[] = ['concepto' => $recargo->codigo, 'importe' => $importe];
        }

        return [round($total, 2), $detalle];
    }

    /**
     * Zona de la entrega: la que ya tiene la guía (trigger), la de su dirección de entrega, o la del
     * punto de entrega (cotizaciones de guías sin guardar).
     */
    private function entregaEnZonaExtendida(Guia $guia): bool
    {
        $zonaId = $guia->zona_entrega_id
            ?? ($guia->direccion_entrega_id ? DB::table('direccion')->where('id', $guia->direccion_entrega_id)->value('zona_reparto_id') : null)
            ?? ($guia->punto_entrega ? DB::selectOne('select fn_zona_de_punto(?::geography) as id', [$guia->punto_entrega])->id : null);

        return $zonaId !== null && DB::table('zona_reparto')->where('id', $zonaId)->where('es_extendida', true)->exists();
    }

    /**
     * `condicion` JSONB (sección 7 del .sql): {"largo_cm_mayor":120},
     * {"dia_semana":[6]}. `solo_cod`/`sobre` son extensiones propias (no
     * están en el .sql) para expresar el recargo por COD de la sección 6.3
     * ("% del monto a cobrar") con el mismo mecanismo genérico.
     *
     * Largo y peso miran cada pieza: con varias, el recargo aplica si ALGUNA lo supera (una vez por guía).
     */
    private function aplicaCondicion(?array $condicion, Guia $guia, Collection $piezas): bool
    {
        if (! $condicion) {
            return true;
        }

        if (isset($condicion['dia_semana']) && ! in_array((int) now(Calendario::ZONA)->isoWeekday(), $condicion['dia_semana'], true)) {
            return false;
        }

        if (isset($condicion['largo_cm_mayor']) && ! $piezas->contains(fn (Pieza $p) => (float) ($p->largo_cm ?? 0) > $condicion['largo_cm_mayor'])) {
            return false;
        }

        // StageADMIN (ADM-09): las claves que acepta el constructor de condiciones están en `RecargoCondicion`.
        if (isset($condicion['peso_kg_mayor']) && ! $piezas->contains(fn (Pieza $p) => (float) ($p->peso_kg ?? 0) > $condicion['peso_kg_mayor'])) {
            return false;
        }

        if (($condicion['solo_cod'] ?? false) && $guia->modalidad_pago !== 'COD') {
            return false;
        }

        if (($condicion['zona_extendida'] ?? false) && ! $this->entregaEnZonaExtendida($guia)) {
            return false;
        }

        return true;
    }
}
