<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Guia;
use App\Models\Itinerario;
use App\Models\Transportista;
use App\Support\Log\RedTramos;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-11 Red de hubs y tramos: por dónde viaja una pieza entre sucursales y hubs.
 *
 * - Mapa: nodos (sucursales y hubs) y tramos con su frecuencia semanal (grosor de la línea).
 * - Tabla de tramos (itinerarios): origen, destino, transportista, días, salida, corte, tránsito,
 *   costo, vigencia, activo y cuántas guías en curso lo tienen en su plan.
 * - Simulador: camino ("SCZ → HUB CBB → LPZ"), ETA por tramo, tiempo total, fecha estimada si se
 *   registra ahora y código de ruteo de la etiqueta.
 * - Desactivar un tramo replanifica las guías que lo tenían pendiente.
 *
 * Cada guía nueva entre sucursales distintas guarda su plan de tramos (ETA por tramo) y su código de
 * ruteo. Horas de La Paz.
 */
#[Group('LOG-11 Red de hubs y tramos', weight: 11)]
class RedController extends Controller
{
    public function __construct(private RedTramos $red) {}

    /** Vista mapa: nodos y tramos activos agrupados por origen → destino. */
    public function mapa(): JsonResponse
    {
        $hoy = now()->setTimezone(RedTramos::ZONA)->toDateString();
        $tramos = $this->vigentes($hoy)
            ->join('transportista', 'transportista.id', '=', 'itinerario.transportista_id')
            ->groupBy('itinerario.sucursal_origen_id', 'itinerario.sucursal_destino_id')
            ->selectRaw('itinerario.sucursal_origen_id as origen_id, itinerario.sucursal_destino_id as destino_id, count(*) as itinerarios,
                sum(cardinality(itinerario.dias_semana)) as salidas_semana, min(itinerario.minutos_transito) as minutos_min,
                string_agg(distinct transportista.nombre, \', \') as transportistas')
            ->orderBy('itinerario.sucursal_origen_id')->orderBy('itinerario.sucursal_destino_id')->get();

        return response()->json(['data' => [
            'nodos' => DB::table('branches')->where('activa', true)
                ->selectRaw('id, abreviatura, name, tipo, es_hub_transito, ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng')->orderBy('name')->get()
                ->map(fn ($b) => ['id' => $b->id, 'abreviatura' => $b->abreviatura, 'nombre' => $b->name, 'tipo' => $b->tipo,
                    /** Hub de tránsito (cuadrado grande en el mapa). */
                    'es_hub' => (bool) $b->es_hub_transito,
                    'lat' => $b->lat !== null ? (float) $b->lat : null, 'lng' => $b->lng !== null ? (float) $b->lng : null]),
            'tramos' => $tramos->map(fn ($t) => [
                'origen_id' => $t->origen_id, 'destino_id' => $t->destino_id, 'itinerarios' => (int) $t->itinerarios,
                /** Salidas por semana: el grosor de la línea. */
                'salidas_semana' => (int) $t->salidas_semana,
                'minutos_transito_min' => (int) $t->minutos_min, 'transportistas' => $t->transportistas,
            ]),
        ]]);
    }

    #[QueryParameter('origen_id', type: 'int', required: true)]
    #[QueryParameter('destino_id', type: 'int', required: true)]
    public function simular(Request $request): JsonResponse
    {
        $d = $request->validate([
            'origen_id' => ['required', 'integer', 'exists:branches,id'], 'destino_id' => ['required', 'integer', 'exists:branches,id'],
        ]);
        $plan = $this->red->plan($d['origen_id'], $d['destino_id']);
        $origen = Branch::find($d['origen_id']);
        $destino = Branch::find($d['destino_id']);

        return response()->json(['data' => [
            /** "SCZ → HUB CBB → LPZ" */
            'camino' => $plan['sin_camino'] ? null : RedTramos::texto($plan, $origen->abreviatura ?: $origen->name),
            'sin_camino' => $plan['sin_camino'],
            'tramos' => $plan['tramos'],
            'minutos_total' => $plan['minutos_total'],
            'llegada' => $plan['llegada'],
            /** Si se registra ahora. */
            'fecha_estimada' => $plan['llegada'] ? substr($plan['llegada'], 0, 10) : null,
            /** Ciudad destino · hub (la zona de reparto se suma con la dirección de la guía). */
            'codigo_ruteo' => $plan['sin_camino'] ? null : $this->red->codigoRuteo($destino->ciudad_id, $plan),
        ]]);
    }

    #[QueryParameter('origen_id', type: 'int')]
    #[QueryParameter('destino_id', type: 'int')]
    #[QueryParameter('transportista_id', type: 'int')]
    #[QueryParameter('activo', type: 'bool', description: 'Sin el filtro, todos.')]
    public function tramos(Request $request): JsonResponse
    {
        $f = $request->validate([
            'origen_id' => ['sometimes', 'integer'], 'destino_id' => ['sometimes', 'integer'], 'transportista_id' => ['sometimes', 'integer'],
            'activo' => ['sometimes', 'boolean'],
        ]);
        $lista = Itinerario::with(['transportista:id,nombre,abreviatura', 'sucursalOrigen:id,abreviatura,name', 'sucursalDestino:id,abreviatura,name'])
            ->when(isset($f['origen_id']), fn ($q) => $q->where('sucursal_origen_id', $f['origen_id']))
            ->when(isset($f['destino_id']), fn ($q) => $q->where('sucursal_destino_id', $f['destino_id']))
            ->when(isset($f['transportista_id']), fn ($q) => $q->where('transportista_id', $f['transportista_id']))
            ->when(isset($f['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->orderBy('sucursal_origen_id')->orderBy('sucursal_destino_id')->orderBy('hora_salida')->get();
        $guias = $this->guiasActivas($lista->pluck('id')->all());

        return response()->json(['data' => $lista->map(fn (Itinerario $i) => $this->tramoJson($i, $guias[$i->id] ?? 0))->values()]);
    }

    public function crearTramo(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasTramo(true));
        $this->exigirPermisoEnSucursal($request, 'red.configurar', $d['sucursal_origen_id']);
        $this->validarTramo($d);
        $i = Itinerario::create($d + ['vigente_desde' => now()->setTimezone(RedTramos::ZONA)->toDateString()]);

        return response()->json(['data' => $this->tramoJson($i->fresh(['transportista', 'sucursalOrigen', 'sucursalDestino']), 0)], 201);
    }

    public function editarTramo(Request $request, int $itinerario): JsonResponse
    {
        $i = Itinerario::findOrFail($itinerario);
        $this->exigirPermisoEnSucursal($request, 'red.configurar', $i->sucursal_origen_id);
        $d = $request->validate($this->reglasTramo(false));
        $nuevo = $d + ['sucursal_origen_id' => $i->sucursal_origen_id, 'sucursal_destino_id' => $i->sucursal_destino_id,
            'hora_salida' => substr($i->hora_salida, 0, 5), 'hora_corte' => substr($i->hora_corte, 0, 5)];
        $this->validarTramo($nuevo);
        if (isset($d['sucursal_origen_id'])) {
            $this->exigirPermisoEnSucursal($request, 'red.configurar', $d['sucursal_origen_id']);
        }
        $i->update($d);

        return response()->json(['data' => $this->tramoJson($i->fresh(['transportista', 'sucursalOrigen', 'sucursalDestino']), $this->guiasActivas([$i->id])[$i->id] ?? 0)]);
    }

    /**
     * Desactivar un tramo: las guías en curso que lo tenían pendiente se replanifican por otro camino
     * (`replanificar: false` para no tocarlas). Responde cuántas guías activas lo usaban.
     */
    public function desactivarTramo(Request $request, int $itinerario): JsonResponse
    {
        $i = Itinerario::findOrFail($itinerario);
        $this->exigirPermisoEnSucursal($request, 'red.configurar', $i->sucursal_origen_id);
        $d = $request->validate(['replanificar' => ['sometimes', 'boolean']]);
        if (! $i->activo) {
            throw ValidationException::withMessages(['itinerario' => 'El tramo ya está inactivo.']);
        }
        $activas = $this->guiasActivas([$i->id])[$i->id] ?? 0;
        $i->update(['activo' => false]);

        $replanificadas = 0;
        $sinCamino = [];
        if ($d['replanificar'] ?? true) {
            $ids = RedTramos::guiasActivasPorItinerario()->where('guia_tramo.itinerario_id', $i->id)->where('guia_tramo.estado', 'PLANIFICADO')
                ->distinct()->pluck('guia.id');
            foreach (Guia::whereIn('id', $ids)->get() as $g) {
                $this->red->replanificarGuia($g) ? $replanificadas++ : $sinCamino[] = $g->numero;
            }
        }

        return response()->json(['data' => [
            'tramo' => $this->tramoJson($i->fresh(['transportista', 'sucursalOrigen', 'sucursalDestino']), 0),
            'guias_activas' => $activas,
            'replanificadas' => $replanificadas,
            /** Guías que se quedaron sin camino a su destino (revisar la red). */
            'sin_camino' => $sinCamino,
        ]]);
    }

    public function transportistas(): JsonResponse
    {
        $tramos = DB::table('itinerario')->where('activo', true)->groupBy('transportista_id')->selectRaw('transportista_id, count(*) as n')->pluck('n', 'transportista_id');

        return response()->json(['data' => [
            'transportistas' => Transportista::orderBy('nombre')->get()->map(fn (Transportista $t) => $this->transportistaJson($t, (int) ($tramos[$t->id] ?? 0)))->values(),
            /** Para el selector de tipo. */
            'tipos' => DB::table('tipo_transporte')->whereIn('ambito', ['TRONCAL', 'AEREO'])->orderBy('codigo')->get(['codigo', 'descripcion']),
        ]]);
    }

    public function crearTransportista(Request $request): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'red.configurar', null);
        $d = $request->validate($this->reglasTransportista(null));
        $t = Transportista::create(['abreviatura' => mb_strtoupper($d['abreviatura'])] + $d);

        return response()->json(['data' => $this->transportistaJson($t->fresh(), 0)], 201);
    }

    public function editarTransportista(Request $request, int $transportista): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'red.configurar', null);
        $t = Transportista::findOrFail($transportista);
        $d = $request->validate($this->reglasTransportista($t->id));
        $activos = Itinerario::where('transportista_id', $t->id)->where('activo', true)->count();
        if (($d['activo'] ?? true) === false && $activos) {
            throw ValidationException::withMessages(['activo' => "Tiene {$activos} tramo(s) activo(s): desactivalos primero."]);
        }
        if (isset($d['abreviatura'])) {
            $d['abreviatura'] = mb_strtoupper($d['abreviatura']);
        }
        $t->update($d);

        return response()->json(['data' => $this->transportistaJson($t->fresh(), $activos)]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function vigentes(string $hoy)
    {
        return DB::table('itinerario')->where('itinerario.activo', true)->where('itinerario.vigente_desde', '<=', $hoy)
            ->where(fn ($q) => $q->whereNull('itinerario.vigente_hasta')->orWhere('itinerario.vigente_hasta', '>=', $hoy));
    }

    /** @return array<int, int> guías en curso con un tramo pendiente por cada itinerario */
    private function guiasActivas(array $ids): array
    {
        return RedTramos::guiasActivasPorItinerario()->whereIn('guia_tramo.itinerario_id', $ids)
            ->groupBy('guia_tramo.itinerario_id')->selectRaw('guia_tramo.itinerario_id, count(distinct guia.id) as n')
            ->pluck('n', 'itinerario_id')->map(fn ($n) => (int) $n)->all();
    }

    private function reglasTramo(bool $nuevo): array
    {
        $r = $nuevo ? 'required' : 'sometimes';

        return [
            'transportista_id' => [$r, 'integer', Rule::exists('transportista', 'id')->where('activo', true)],
            'sucursal_origen_id' => [$r, 'integer', 'exists:branches,id'],
            'sucursal_destino_id' => [$r, 'integer', 'exists:branches,id', ...($nuevo ? ['different:sucursal_origen_id'] : [])],
            /** Días ISO: 1 = lunes … 7 = domingo. */
            'dias_semana' => [$r, 'array', 'min:1', 'max:7'], 'dias_semana.*' => ['integer', 'between:1,7', 'distinct'],
            'hora_salida' => [$r, 'date_format:H:i'],
            /** Hasta qué hora se recibe carga para esa salida (el mismo día). */
            'hora_corte' => [$r, 'date_format:H:i'],
            'minutos_transito' => [$r, 'integer', 'min:1', 'max:20160'],
            'costo' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'vigente_desde' => ['sometimes', 'date_format:Y-m-d'],
            'vigente_hasta' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:vigente_desde'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    private function validarTramo(array $d): void
    {
        if ((int) $d['sucursal_origen_id'] === (int) $d['sucursal_destino_id']) {
            throw ValidationException::withMessages(['sucursal_destino_id' => 'El destino tiene que ser otra sucursal.']);
        }
        if ($d['hora_corte'] > $d['hora_salida']) {
            throw ValidationException::withMessages(['hora_corte' => 'El corte tiene que ser antes de la salida.']);
        }
    }

    private function reglasTransportista(?int $id): array
    {
        $r = $id ? 'sometimes' : 'required';

        return [
            'nombre' => [$r, 'string', 'max:120'],
            'abreviatura' => [$r, 'string', 'max:12', function ($attr, $v, $fail) use ($id) {
                if (DB::table('transportista')->whereRaw('lower(abreviatura) = lower(?)', [$v])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
                    $fail('Ya hay un transportista con esa abreviatura.');
                }
            }],
            'tipo_transporte' => [$r, Rule::exists('tipo_transporte', 'codigo')],
            'nit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:20'],
            'contacto' => ['sometimes', 'nullable', 'string', 'max:120'],
            'direccion' => ['sometimes', 'nullable', 'string', 'max:300'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }

    private function tramoJson(Itinerario $i, int $guiasActivas): array
    {
        $nodo = fn ($b) => $b ? ['id' => $b->id, 'abreviatura' => $b->abreviatura, 'nombre' => $b->name] : null;

        return [
            'id' => $i->id,
            'origen' => $nodo($i->sucursalOrigen), 'destino' => $nodo($i->sucursalDestino),
            'transportista' => $i->transportista ? ['id' => $i->transportista->id, 'nombre' => $i->transportista->nombre, 'abreviatura' => $i->transportista->abreviatura] : null,
            'dias_semana' => $i->dias_semana,
            'salida' => substr((string) $i->hora_salida, 0, 5), 'corte' => substr((string) $i->hora_corte, 0, 5),
            'minutos_transito' => (int) $i->minutos_transito,
            'costo' => $i->costo !== null ? (float) $i->costo : null,
            'vigente_desde' => $i->getRawOriginal('vigente_desde'), 'vigente_hasta' => $i->getRawOriginal('vigente_hasta'),
            'activo' => (bool) $i->activo,
            /** Guías en curso con este tramo pendiente o en viaje (desactivarlo las replanifica). */
            'guias_activas' => $guiasActivas,
        ];
    }

    private function transportistaJson(Transportista $t, int $tramosActivos): array
    {
        return [
            'id' => $t->id, 'nombre' => $t->nombre, 'abreviatura' => $t->abreviatura, 'tipo_transporte' => $t->tipo_transporte,
            'nit' => $t->nit, 'telefono' => $t->telefono, 'contacto' => $t->contacto, 'direccion' => $t->direccion,
            'activo' => (bool) $t->activo, 'tramos_activos' => $tramosActivos,
        ];
    }
}
