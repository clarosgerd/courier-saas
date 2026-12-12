<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\Tarifario;
use App\Support\Calendario\Calendario;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageADMIN · ADM-01 Tablero gerencial (solo admin). Filtros: rango de fechas (default últimos 30
 * días), sucursal (origen o destino), servicio y cliente.
 *
 * Indicadores:
 * - envíos y ventas: guías creadas en el rango (sin anuladas), con variación contra el período anterior.
 * - entrega a tiempo %: entregadas en el rango cuyo servicio tiene horas comprometidas, entregadas
 *   dentro de ese plazo desde la creación.
 * - entrega al primer intento %: entregadas sin intentos fallidos previos.
 * - daño o pérdida %: reclamos DANO/PERDIDA sobre las guías del rango.
 * - reclamos abiertos: RECIBIDO/EN_REVISION a hoy.
 * - costo por parada: no disponible (el sistema no registra costos de flota).
 * - calificación promedio: estrellas de las calificaciones del rango.
 */
#[Group('ADM-01 Tablero gerencial', weight: 1)]
class TableroController extends Controller
{
    #[QueryParameter('sucursal_id', type: 'int', description: 'Origen o destino de la guía. Sin él, toda la empresa; obligatorio si `tablero.ver` vale solo en varias sucursales (con una sola, se usa esa).')]
    public function __invoke(Request $request): JsonResponse
    {
        $f = $request->validate([
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date', 'after_or_equal:desde'],
            'sucursal_id' => ['sometimes', 'integer'],
            'servicio_id' => ['sometimes', 'integer'],
            'cliente_id' => ['sometimes', 'integer'],
        ]);
        // Roles por sucursal: con el permiso limitado, el tablero es de una de sus sucursales.
        $f['sucursal_id'] = $this->sucursalParaVista($request, 'tablero.ver', $f['sucursal_id'] ?? null);
        $hasta = Carbon::parse($f['hasta'] ?? Calendario::hoy())->startOfDay();
        $desde = Carbon::parse($f['desde'] ?? $hasta->copy()->subDays(29))->startOfDay();
        $dias = (int) $desde->diffInDays($hasta) + 1;
        [$antDesde, $antHasta] = [$desde->copy()->subDays($dias), $desde->copy()->subDay()];

        $creadas = fn (Carbon $d, Carbon $h) => $this->guias($f)->where('guia.estado', '<>', 'ANU')
            ->where('guia.created_at', '>=', Calendario::inicioDelDia($d))->where('guia.created_at', '<', Calendario::inicioDelDia($h->copy()->addDay()));
        $entregadas = fn () => $this->guias($f)->where('guia.estado', 'ENT')
            ->where('guia.entregada_en', '>=', Calendario::inicioDelDia($desde))->where('guia.entregada_en', '<', Calendario::inicioDelDia($hasta->copy()->addDay()));

        $envios = (clone $creadas($desde, $hasta))->count();
        $ventas = round((float) (clone $creadas($desde, $hasta))->sum('guia.importe_total'), 2);
        $enviosAnt = (clone $creadas($antDesde, $antHasta))->count();
        $ventasAnt = round((float) (clone $creadas($antDesde, $antHasta))->sum('guia.importe_total'), 2);

        $totalEntregadas = $entregadas()->count();
        $primerIntento = $entregadas()->where('guia.intentos_entrega', 0)->count();
        [$medibles, $aTiempo] = $this->aTiempo($entregadas());

        $reclamosDano = DB::table('reclamo')->whereIn('tipo', ['DANO', 'PERDIDA'])
            ->whereIn('guia_id', (clone $creadas($desde, $hasta))->select('guia.id'))->count();
        $reclamosAbiertos = DB::table('reclamo')->whereIn('estado', ['RECIBIDO', 'EN_REVISION'])
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('cliente_id', $id))
            ->when($f['sucursal_id'] ?? null, fn ($q) => $q->whereIn('guia_id', $this->guias($f)->select('guia.id')))->count();
        $calificacion = DB::table('calificacion')->where('created_at', '>=', Calendario::inicioDelDia($desde))->where('created_at', '<', Calendario::inicioDelDia($hasta->copy()->addDay()))
            ->whereIn('guia_id', $this->guias($f)->select('guia.id'))->avg('estrellas');

        return response()->json(['data' => [
            'empresa' => $this->empresa(),
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'dias' => $dias,
                'anterior' => ['desde' => $antDesde->toDateString(), 'hasta' => $antHasta->toDateString()]],
            'kpis' => [
                'envios' => ['valor' => $envios, 'anterior' => $enviosAnt, 'variacion_pct' => $this->variacion($envios, $enviosAnt)],
                'ventas' => ['valor' => $ventas, 'anterior' => $ventasAnt, 'variacion_pct' => $this->variacion($ventas, $ventasAnt)],
                'entrega_a_tiempo_pct' => ['valor' => $this->pct($aTiempo, $medibles), 'medidas' => $medibles],
                'entrega_primer_intento_pct' => ['valor' => $this->pct($primerIntento, $totalEntregadas), 'entregadas' => $totalEntregadas],
                'dano_perdida_pct' => ['valor' => $this->pct($reclamosDano, $envios), 'reclamos' => $reclamosDano],
                'reclamos_abiertos' => ['valor' => $reclamosAbiertos],
                'costo_por_parada' => ['valor' => null, 'nota' => 'No disponible: el sistema todavía no registra costos de flota (combustible, sueldos, mantenimiento).'],
                'calificacion_promedio' => ['valor' => $calificacion !== null ? round((float) $calificacion, 2) : null],
            ],
            'graficos' => [
                'envios_por_dia' => $this->enviosPorDia($f, $desde, $dias, $antDesde),
                'a_tiempo_por_sucursal' => $this->aTiempoPorSucursal($entregadas()),
                'motivos_fallidos' => $this->motivosFallidos($f, $desde, $hasta),
                'top_clientes' => $this->topClientes($creadas($desde, $hasta)),
                'cambios_destinatario' => $this->cambiosDestinatario($f, $desde, $hasta),
            ],
        ]]);
    }

    /**
     * Estado de la empresa en la plataforma y lo mínimo para que el cotizador del sitio y de StageCLI
     * dé precios: un servicio activo y visible para clientes y un tarifario vigente. No depende de
     * los filtros del tablero.
     */
    private function empresa(): array
    {
        $servicios = Servicio::where('activo', true)->where('visible_cliente', true)->count();
        $tarifarios = Tarifario::vigente()->count();

        return [
            /** `trial` (período de prueba), `active` o `suspended`. */
            'estado' => (string) tenant('status'),
            'plan' => tenant()->plan?->name,
            'cotizador' => ['servicios_visibles' => $servicios, 'tarifarios_vigentes' => $tarifarios, 'listo' => $servicios > 0 && $tarifarios > 0],
        ];
    }

    /** Guías con los filtros de sucursal, servicio y cliente. */
    private function guias(array $f): Builder
    {
        return Guia::query()
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w->where('guia.sucursal_origen_id', $id)->orWhere('guia.sucursal_destino_id', $id)))
            ->when($f['servicio_id'] ?? null, fn ($q, $id) => $q->where('guia.servicio_id', $id))
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('guia.cliente_id', $id));
    }

    /** @return array{0: int, 1: int} [medibles (servicio con plazo), a tiempo] */
    private function aTiempo(Builder $entregadas): array
    {
        $fila = $entregadas->join('servicio', 'servicio.id', '=', 'guia.servicio_id')->whereNotNull('servicio.horas_compromiso')
            ->selectRaw('count(*) as medibles, count(*) filter (where guia.entregada_en <= guia.created_at + make_interval(hours => servicio.horas_compromiso)) as a_tiempo')
            ->toBase()->first();

        return [(int) $fila->medibles, (int) $fila->a_tiempo];
    }

    private function aTiempoPorSucursal(Builder $entregadas): array
    {
        return $entregadas->join('servicio', 'servicio.id', '=', 'guia.servicio_id')->whereNotNull('servicio.horas_compromiso')
            ->join('branches', 'branches.id', '=', 'guia.sucursal_destino_id')
            ->groupBy('branches.id', 'branches.name', 'branches.abreviatura')
            ->selectRaw('branches.id, coalesce(branches.abreviatura, branches.name) as sucursal, count(*) as entregadas, count(*) filter (where guia.entregada_en <= guia.created_at + make_interval(hours => servicio.horas_compromiso)) as a_tiempo')
            ->toBase()->get()
            ->map(fn ($r) => ['sucursal_id' => $r->id, 'sucursal' => $r->sucursal, 'entregadas' => (int) $r->entregadas, 'a_tiempo_pct' => $this->pct((int) $r->a_tiempo, (int) $r->entregadas)])
            ->sortByDesc('a_tiempo_pct')->values()->all();
    }

    /** Serie diaria del rango y del período anterior alineado (día 1 con día 1). */
    private function enviosPorDia(array $f, Carbon $desde, int $dias, Carbon $antDesde): array
    {
        $contar = fn (Carbon $d) => $this->guias($f)->where('guia.estado', '<>', 'ANU')
            ->where('guia.created_at', '>=', Calendario::inicioDelDia($d))->where('guia.created_at', '<', Calendario::inicioDelDia($d->copy()->addDays($dias)))
            ->selectRaw(Calendario::diaSql('guia.created_at').' as dia, count(*) as n')->groupByRaw(Calendario::diaSql('guia.created_at'))
            ->toBase()->pluck('n', 'dia');
        [$actual, $anterior] = [$contar($desde), $contar($antDesde)];

        return collect(range(0, $dias - 1))->map(fn ($i) => [
            'fecha' => $desde->copy()->addDays($i)->toDateString(),
            'envios' => (int) ($actual[$desde->copy()->addDays($i)->toDateString()] ?? 0),
            'envios_periodo_anterior' => (int) ($anterior[$antDesde->copy()->addDays($i)->toDateString()] ?? 0),
        ])->all();
    }

    private function motivosFallidos(array $f, Carbon $desde, Carbon $hasta): array
    {
        return DB::table('intento_entrega')
            ->leftJoin('motivo_no_entrega', 'motivo_no_entrega.id', '=', 'intento_entrega.motivo_id')
            ->where('intento_entrega.resultado', 'FALLIDO')
            ->where('intento_entrega.ocurrido_en', '>=', Calendario::inicioDelDia($desde))->where('intento_entrega.ocurrido_en', '<', Calendario::inicioDelDia($hasta->copy()->addDay()))
            ->whereIn('intento_entrega.guia_id', $this->guias($f)->select('guia.id'))
            ->groupBy('motivo_no_entrega.descripcion')
            ->selectRaw("coalesce(motivo_no_entrega.descripcion, 'Sin motivo') as motivo, count(*) as n")
            ->orderByDesc('n')->get()
            ->map(fn ($r) => ['motivo' => $r->motivo, 'intentos' => (int) $r->n])->all();
    }

    private function topClientes(Builder $creadas): array
    {
        return $creadas->join('cliente', 'cliente.id', '=', 'guia.cliente_id')
            ->groupBy('cliente.id', 'cliente.codigo', 'cliente.nombre')
            ->selectRaw('cliente.id, cliente.codigo, cliente.nombre, count(*) as envios, sum(guia.importe_total) as ventas')
            ->orderByDesc('envios')->limit(10)->toBase()->get()
            ->map(fn ($r) => ['cliente_id' => $r->id, 'codigo' => $r->codigo, 'nombre' => $r->nombre, 'envios' => (int) $r->envios, 'ventas' => round((float) $r->ventas, 2)])
            ->all();
    }

    private function cambiosDestinatario(array $f, Carbon $desde, Carbon $hasta): array
    {
        return DB::table('solicitud_cambio_entrega')
            ->where('solicitado_en', '>=', Calendario::inicioDelDia($desde))->where('solicitado_en', '<', Calendario::inicioDelDia($hasta->copy()->addDay()))
            ->whereIn('guia_id', $this->guias($f)->select('guia.id'))
            ->groupBy('tipo')->selectRaw('tipo, count(*) as n')->orderByDesc('n')->get()
            ->map(fn ($r) => ['tipo' => $r->tipo, 'cambios' => (int) $r->n])->all();
    }

    private function pct(int $parte, int $total): ?float
    {
        return $total > 0 ? round($parte * 100 / $total, 1) : null;
    }

    private function variacion(float $actual, float $anterior): ?float
    {
        return $anterior > 0 ? round(($actual - $anterior) * 100 / $anterior, 1) : null;
    }
}
