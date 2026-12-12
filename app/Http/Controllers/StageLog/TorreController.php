<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Excepcion;
use App\Support\Calendario\Calendario;
use App\Support\Log\PosicionesMensajero;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageLOG · LOG-01 Torre de control: toda la operación del día en una pantalla.
 *
 * - KPIs: recojos pendientes, piezas en almacén, en ruta, entregadas hoy, entrega al primer intento
 *   y excepciones abiertas.
 * - Mapa: mensajeros con jornada abierta (posición, estado EN_RUTA / DETENIDO / SIN_SENAL, avance de
 *   su ruta "7 de 18"), zonas de reparto (GeoJSON), sucursales y hubs.
 * - Últimas 5 excepciones y próximas salidas troncales (itinerarios de hoy, corte con cuenta
 *   regresiva y contenedores abiertos hacia ese destino).
 *
 * "Hoy" y las horas de salida son de La Paz (la hora de la operación).
 */
#[Group('LOG-01 Torre de control', weight: 1)]
class TorreController extends Controller
{
    private const ZONA = 'America/La_Paz';

    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal (selector de la barra superior). Sin ella, toda la empresa; obligatoria si `torre.ver` vale solo en varias sucursales.')]
    public function __invoke(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['sometimes', 'integer']]);
        $s = $this->sucursalParaVista($request, 'torre.ver', $d['sucursal_id'] ?? null);
        $hoy = now()->setTimezone(self::ZONA)->toDateString();
        $ahoraLocal = now()->setTimezone(self::ZONA);
        // Rango de hoy (La Paz) en la hora de pared con la que escribe la app.
        $desde = $ahoraLocal->copy()->startOfDay()->utc()->format('Y-m-d H:i:s');
        $hasta = $ahoraLocal->copy()->endOfDay()->utc()->format('Y-m-d H:i:s');
        $guias = fn (string $col = 'sucursal_destino_id') => DB::table('guia')->when($s, fn (Builder $q) => $q->where($col, $s));

        $entregadas = $guias()->where('estado', 'ENT')->whereBetween('entregada_en', [$desde, $hasta]);
        $nEntregadas = (clone $entregadas)->count();

        return response()->json(['data' => [
            'sucursal_id' => $s,
            'kpis' => [
                'recojos_pendientes' => DB::table('solicitud_recojo')->whereIn('estado', ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'])
                    ->whereRaw("(ventana_desde AT TIME ZONE 'UTC')::date <= ?", [$hoy])->when($s, fn ($q) => $q->where('sucursal_id', $s))->count(),
                'piezas_en_almacen' => DB::table('pieza')->join('guia', 'guia.id', '=', 'pieza.guia_id')
                    ->where(fn ($q) => $q->where(fn ($w) => $w->where('pieza.estado', 'ALO')->when($s, fn ($x) => $x->where('guia.sucursal_origen_id', $s)))
                        ->orWhere(fn ($w) => $w->whereIn('pieza.estado', ['ALD', 'CUS'])->when($s, fn ($x) => $x->where('guia.sucursal_destino_id', $s))))->count(),
                'en_ruta' => $guias()->where('estado', 'RUT')->count(),
                'entregadas_hoy' => $nEntregadas,
                'primer_intento_pct' => $nEntregadas ? round(100 * (clone $entregadas)->where('intentos_entrega', 0)->count() / $nEntregadas, 1) : null,
                'excepciones_abiertas' => Excepcion::where('estado', '<>', 'CERRADA')->when($s, fn ($q) => $q->where('sucursal_id', $s))->count(),
            ],
            'mensajeros' => $this->mensajeros($s),
            'zonas' => DB::table('zona_reparto')->where('activa', true)->when($s, fn ($q) => $q->where('sucursal_id', $s))
                ->selectRaw('id, codigo, nombre, es_extendida, ST_AsGeoJSON(area) as area')->orderBy('codigo')->get()
                ->map(fn ($z) => ['id' => $z->id, 'codigo' => $z->codigo, 'nombre' => $z->nombre, 'es_extendida' => (bool) $z->es_extendida, 'area' => json_decode($z->area, true)]),
            'sucursales' => DB::table('branches')->where('activa', true)
                ->selectRaw('id, abreviatura, name, es_hub_transito, ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng')->orderBy('name')->get()
                ->map(fn ($b) => ['id' => $b->id, 'abreviatura' => $b->abreviatura, 'nombre' => $b->name, 'es_hub' => (bool) $b->es_hub_transito,
                    'lat' => $b->lat !== null ? (float) $b->lat : null, 'lng' => $b->lng !== null ? (float) $b->lng : null]),
            'excepciones' => Excepcion::with('guia:id,numero')->where('estado', '<>', 'CERRADA')->when($s, fn ($q) => $q->where('sucursal_id', $s))
                ->latest('detectada_en')->limit(5)->get()->map(fn (Excepcion $e) => [
                    'id' => $e->id, 'tipo' => $e->tipo, 'severidad' => $e->severidad, 'guia' => $e->guia?->numero,
                    'detectada_en' => Calendario::local($e->getRawOriginal('detectada_en')),
                ]),
            'salidas' => $this->salidas($s, $ahoraLocal),
        ]]);
    }

    /** Mensajeros con jornada abierta: posición, estado y avance de la ruta del día. */
    private function mensajeros(?int $s): array
    {
        $filas = DB::table('jornada')->join('users', 'users.id', '=', 'jornada.user_id')->where('jornada.estado', 'ABIERTA')
            ->when($s, fn ($q) => $q->where('jornada.sucursal_id', $s))
            ->selectRaw('users.id, users.name, users.phone, jornada.id as jornada_id, jornada.vehiculo_id, jornada.sucursal_id, '.PosicionesMensajero::COLUMNAS)
            ->orderBy('users.name')->get();
        $avance = DB::table('tarea')->join('ruta', 'ruta.id', '=', 'tarea.ruta_id')->whereIn('ruta.jornada_id', $filas->pluck('jornada_id'))
            ->selectRaw("ruta.jornada_id, ruta.id as ruta_id, count(*) as total, count(*) filter (where tarea.estado in ('COMPLETADA', 'FALLIDA')) as hechas")
            ->groupBy('ruta.jornada_id', 'ruta.id')->get()->keyBy('jornada_id');

        return $filas->map(fn ($m) => [
            'id' => $m->id, 'nombre' => $m->name, 'celular' => $m->phone, 'sucursal_id' => $m->sucursal_id, 'vehiculo_id' => $m->vehiculo_id,
            'posicion' => PosicionesMensajero::estado($m),
            /** "7 de 18": paradas atendidas (entregadas o fallidas) de su ruta del día. */
            'ruta' => isset($avance[$m->jornada_id]) ? ['id' => $avance[$m->jornada_id]->ruta_id, 'hechas' => (int) $avance[$m->jornada_id]->hechas, 'total' => (int) $avance[$m->jornada_id]->total] : null,
        ])->values()->all();
    }

    /** Próximas salidas troncales de hoy: corte, cuenta regresiva y lo consolidado hacia ese destino. */
    private function salidas(?int $s, $ahoraLocal): array
    {
        $hora = $ahoraLocal->format('H:i:s');
        $hoy = $ahoraLocal->toDateString();

        return DB::table('itinerario')->join('transportista', 'transportista.id', '=', 'itinerario.transportista_id')
            ->join('branches as destino', 'destino.id', '=', 'itinerario.sucursal_destino_id')
            ->where('itinerario.activo', true)->where('itinerario.vigente_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('itinerario.vigente_hasta')->orWhere('itinerario.vigente_hasta', '>=', $hoy))
            ->whereRaw('?::smallint = ANY (itinerario.dias_semana)', [$ahoraLocal->isoWeekday()])
            ->where('itinerario.hora_salida', '>', $hora)->when($s, fn ($q) => $q->where('itinerario.sucursal_origen_id', $s))
            ->orderBy('itinerario.hora_salida')->limit(8)
            ->get(['itinerario.*', 'transportista.nombre as transportista', 'destino.abreviatura as destino'])
            ->map(function ($i) use ($ahoraLocal) {
                $corte = $ahoraLocal->copy()->setTimeFromTimeString($i->hora_corte);
                $contenedores = DB::table('contenedor')->where('estado', 'ABIERTO')->where('sucursal_origen_id', $i->sucursal_origen_id)
                    ->where('sucursal_destino_id', $i->sucursal_destino_id)->selectRaw('count(*) as n, coalesce(sum((select count(*) from contenedor_pieza cp where cp.contenedor_id = contenedor.id)), 0) as piezas')->first();

                return [
                    'itinerario_id' => $i->id, 'transportista' => $i->transportista, 'destino' => $i->destino,
                    'salida' => substr($i->hora_salida, 0, 5), 'corte' => substr($i->hora_corte, 0, 5),
                    /** Minutos que faltan para el cierre (negativo = ya cerró la carga). */
                    'minutos_para_corte' => (int) floor(($corte->getTimestamp() - $ahoraLocal->getTimestamp()) / 60),
                    'consolidacion' => ['contenedores_abiertos' => (int) $contenedores->n, 'piezas' => (int) $contenedores->piezas],
                ];
            })->values()->all();
    }
}
