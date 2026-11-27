<?php

namespace App\Support\Log;

use App\Models\Branch;
use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\Itinerario;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-11 Red de hubs y tramos.
 *
 * Camino: `fn_plan_tramos` (el de menor tiempo de tránsito sobre los itinerarios activos, hasta 4
 * tramos). ETA por tramo: la pieza toma la primera salida del itinerario cuyo corte todavía no pasó
 * (día de la semana e itinerario vigente ese día); llega a la salida + tránsito y desde ahí sigue
 * al próximo tramo. Las horas son de La Paz.
 *
 * Código de ruteo de la etiqueta (para clasificar sin consultar el sistema): ciudad destino · hub
 * de tránsito al que se manda primero · zona de reparto, por ejemplo `VVI · CBB · Z07`.
 */
class RedTramos
{
    public const ZONA = 'America/La_Paz';

    /** Días hacia adelante en que se busca una salida. */
    private const DIAS_BUSQUEDA = 14;

    /**
     * @return array{tramos: list<array>, minutos_total: int|null, llegada: string|null, sin_camino: bool}
     */
    public function plan(int $origenId, int $destinoId, ?Carbon $desde = null): array
    {
        $t = ($desde ?? now())->copy()->setTimezone(self::ZONA);
        $inicio = $t->copy();
        if ($origenId === $destinoId) {
            return ['tramos' => [], 'minutos_total' => 0, 'llegada' => $t->format('Y-m-d H:i'), 'sin_camino' => false];
        }
        $camino = GuiaTramo::planificar($origenId, $destinoId);
        if (! $camino) {
            return ['tramos' => [], 'minutos_total' => null, 'llegada' => null, 'sin_camino' => true];
        }
        $itinerarios = Itinerario::with('transportista:id,nombre,abreviatura')->whereIn('id', array_column($camino, 'itinerario_id'))->get()->keyBy('id');
        $sucursales = Branch::whereIn('id', [...array_column($camino, 'sucursal_desde_id'), $destinoId])->get(['id', 'abreviatura', 'name', 'es_hub_transito'])->keyBy('id');

        $tramos = [];
        foreach ($camino as $c) {
            $i = $itinerarios[$c->itinerario_id];
            $salida = $this->proximaSalida($i, $t);
            $llegada = $salida?->copy()->addMinutes($i->minutos_transito);
            $tramos[] = [
                'orden' => (int) $c->orden,
                'desde' => $this->nodo($sucursales[$c->sucursal_desde_id] ?? null),
                'hasta' => $this->nodo($sucursales[$c->sucursal_hasta_id] ?? null),
                'itinerario_id' => $i->id,
                'transportista' => $i->transportista?->nombre,
                'minutos_transito' => (int) $i->minutos_transito,
                'corte' => $salida ? $salida->copy()->setTimeFromTimeString($i->hora_corte)->format('Y-m-d H:i') : null,
                'eta_salida' => $salida?->format('Y-m-d H:i'),
                'eta_llegada' => $llegada?->format('Y-m-d H:i'),
            ];
            if (! $llegada) {
                return ['tramos' => $tramos, 'minutos_total' => null, 'llegada' => null, 'sin_camino' => true];
            }
            $t = $llegada;
        }

        return [
            'tramos' => $tramos,
            'minutos_total' => (int) round(($t->getTimestamp() - $inicio->getTimestamp()) / 60),
            'llegada' => $t->format('Y-m-d H:i'),
            'sin_camino' => false,
        ];
    }

    /** "SCZ → HUB CBB → LPZ" */
    public static function texto(array $plan, ?string $origen = null): ?string
    {
        if (! $plan['tramos']) {
            return $origen;
        }
        $nombres = [$plan['tramos'][0]['desde']['texto']];
        foreach ($plan['tramos'] as $tr) {
            $nombres[] = $tr['hasta']['texto'];
        }

        return implode(' → ', $nombres);
    }

    /** Ciudad destino · primer hub de tránsito · zona de reparto. */
    public function codigoRuteo(?int $ciudadDestinoId, array $plan, ?int $zonaId = null): ?string
    {
        $partes = [
            $ciudadDestinoId ? DB::table('ciudad')->where('id', $ciudadDestinoId)->value('codigo') : null,
            count($plan['tramos']) > 1 ? $plan['tramos'][0]['hasta']['abreviatura'] : null,
            $zonaId ? DB::table('zona_reparto')->where('id', $zonaId)->value('codigo') : null,
        ];
        $codigo = implode(' · ', array_filter($partes));

        return $codigo !== '' ? mb_substr($codigo, 0, 20) : null;
    }

    /**
     * Plan de tramos de una guía nueva (entre sucursales distintas) con su ETA por tramo, código de
     * ruteo y, si no la tenía, la fecha estimada de llegada.
     */
    public function planificarGuia(Guia $guia): void
    {
        $plan = $this->plan($guia->sucursal_origen_id, $guia->sucursal_destino_id);
        DB::transaction(function () use ($guia, $plan) {
            $this->guardarTramos($guia, $plan, 1);
            $guia->update(array_filter([
                'codigo_ruteo' => $this->codigoRuteo($guia->ciudad_destino_id, $plan, $guia->zona_entrega_id),
                'fecha_estimada' => $guia->fecha_estimada ? null : ($plan['llegada'] && $plan['tramos'] ? substr($plan['llegada'], 0, 10) : null),
            ]));
        });
    }

    /**
     * Un tramo dejó de existir: los tramos pendientes de la guía quedan REPLANIFICADO y se calcula el
     * camino de nuevo desde donde está (el inicio del primer tramo pendiente).
     *
     * @return bool false si ya no hay camino
     */
    public function replanificarGuia(Guia $guia): bool
    {
        $pendientes = GuiaTramo::where('guia_id', $guia->id)->where('estado', 'PLANIFICADO')->orderBy('orden')->get();
        if ($pendientes->isEmpty()) {
            return true;
        }
        $plan = $this->plan($pendientes->first()->sucursal_desde_id, $guia->sucursal_destino_id);
        DB::transaction(function () use ($guia, $plan) {
            GuiaTramo::where('guia_id', $guia->id)->where('estado', 'PLANIFICADO')->update(['estado' => 'REPLANIFICADO']);
            $this->guardarTramos($guia, $plan, (int) GuiaTramo::where('guia_id', $guia->id)->max('orden') + 1);
            $guia->update(['codigo_ruteo' => $this->codigoRuteo($guia->ciudad_destino_id, $plan, $guia->zona_entrega_id) ?? $guia->codigo_ruteo]);
        });

        return ! $plan['sin_camino'];
    }

    /** Guías en curso (no entregadas, anuladas ni devueltas) con un tramo pendiente por este itinerario. */
    public static function guiasActivasPorItinerario(): Builder
    {
        return DB::table('guia_tramo')->join('guia', 'guia.id', '=', 'guia_tramo.guia_id')
            ->whereIn('guia_tramo.estado', ['PLANIFICADO', 'EN_CURSO'])->whereNotIn('guia.estado', ['ENT', 'ANU', 'DEV']);
    }

    private function guardarTramos(Guia $guia, array $plan, int $orden): void
    {
        foreach ($plan['tramos'] as $tr) {
            GuiaTramo::create([
                'guia_id' => $guia->id, 'orden' => $orden++, 'sucursal_desde_id' => $tr['desde']['id'], 'sucursal_hasta_id' => $tr['hasta']['id'],
                'itinerario_id' => $tr['itinerario_id'],
                // Hora de La Paz, sin zona: la base la lee en su zona (La Paz), como las franjas de recojo.
                'eta_salida' => $tr['eta_salida'] ? $tr['eta_salida'].':00' : null,
                'eta_llegada' => $tr['eta_llegada'] ? $tr['eta_llegada'].':00' : null,
            ]);
        }
    }

    /** Primera salida del itinerario cuyo corte es igual o posterior a `$t` (hora de La Paz). */
    private function proximaSalida(Itinerario $i, Carbon $t): ?Carbon
    {
        for ($k = 0; $k <= self::DIAS_BUSQUEDA; $k++) {
            $dia = $t->copy()->startOfDay()->addDays($k);
            $fecha = $dia->toDateString();
            if (! in_array($dia->isoWeekday(), $i->dias_semana, true)
                || $i->getRawOriginal('vigente_desde') > $fecha
                || ($i->getRawOriginal('vigente_hasta') && $i->getRawOriginal('vigente_hasta') < $fecha)) {
                continue;
            }
            if ($dia->copy()->setTimeFromTimeString($i->hora_corte)->lt($t)) {
                continue;
            }

            return $dia->copy()->setTimeFromTimeString($i->hora_salida);
        }

        return null;
    }

    private function nodo(?Branch $b): ?array
    {
        return $b ? ['id' => $b->id, 'abreviatura' => $b->abreviatura, 'es_hub' => (bool) $b->es_hub_transito,
            'texto' => ($b->es_hub_transito ? 'HUB ' : '').($b->abreviatura ?: $b->name)] : null;
    }
}
