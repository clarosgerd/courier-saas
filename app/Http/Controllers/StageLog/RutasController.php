<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Support\Rutas\PlanificadorRutas;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-04 Planificación de rutas de entrega.
 *
 * Paso 1 (`GET /log/rutas/planificacion`): piezas para reparto en la fecha por zona (excluye las que
 * el destinatario pasó a otra fecha) y mensajeros con vehículo (capacidad kg y m³), zonas habituales
 * y ocupación (paso 2). Paso 3 (`POST /log/rutas/optimizar`): una ruta borrador por mensajero con sus
 * zonas, ordenada por el optimizador (ventanas y capacidad). `GET /log/rutas`: las rutas de la fecha
 * con sus paradas, km, duración, fin estimado y las que no entran en su ventana.
 *
 * Acciones: mover paradas entre rutas, posponer una al día siguiente, re-optimizar, bloquear y
 * publicar (tareas a los celulares + WhatsApp del día con la ventana). Horas de La Paz.
 */
#[Group('LOG-04 Rutas de entrega', weight: 4)]
class RutasController extends Controller
{
    public function __construct(private PlanificadorRutas $plan) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d (La Paz). Default hoy.')]
    public function planificacion(Request $request): JsonResponse
    {
        [$s, $fecha] = $this->sucursalYFecha($request);
        $paradas = $this->plan->disponibles($s, $fecha);

        return response()->json(['data' => [
            'sucursal_id' => $s, 'fecha' => $fecha,
            /** Paso 1: tarjetas por zona (cantidad, peso, volumen, con ventana). */
            'zonas' => $this->plan->porZona($paradas),
            /** Paso 2: mensajeros con capacidad y ocupación. */
            'mensajeros' => $this->plan->mensajeros($s, $fecha),
            'paradas' => $paradas->map(fn ($p) => $this->paradaJson($p))->values(),
        ]]);
    }

    /** Paso 3: "Optimizar rutas" con la asignación zona × mensajero. `zona_ids` admite null (sin zona). */
    public function optimizar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'fecha' => ['sometimes', 'date_format:Y-m-d'],
            'asignaciones' => ['required', 'array', 'min:1', 'max:100'],
            'asignaciones.*.user_id' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')->where('role', 'mensajero')->where('is_active', true)],
            'asignaciones.*.zona_ids' => ['present', 'array'],
            'asignaciones.*.zona_ids.*' => ['nullable', 'integer'],
        ]);
        $fecha = $d['fecha'] ?? now()->setTimezone(PlanificadorRutas::ZONA)->toDateString();
        $zonas = collect($d['asignaciones'])->flatMap(fn ($a) => $a['zona_ids']);
        if ($zonas->count() !== $zonas->unique()->count()) {
            throw ValidationException::withMessages(['asignaciones' => 'Una zona va a un solo mensajero.']);
        }
        $r = $this->plan->optimizar($d['sucursal_id'], $fecha, $d['asignaciones']);

        return response()->json(['data' => $this->rutasJson($d['sucursal_id'], $fecha) + ['sin_asignar' => $r['sin_asignar']]]);
    }

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d (La Paz). Default hoy.')]
    public function index(Request $request): JsonResponse
    {
        [$s, $fecha] = $this->sucursalYFecha($request);

        return response()->json(['data' => $this->rutasJson($s, $fecha)]);
    }

    /** Mover una parada a otra ruta (al final o en `posicion`, desde 1). */
    public function mover(Request $request, int $tarea): JsonResponse
    {
        $t = $this->tarea($request, $tarea);
        $d = $request->validate(['ruta_id' => ['required', 'integer'], 'posicion' => ['nullable', 'integer', 'min:1']]);
        $destino = Ruta::findOrFail($d['ruta_id']);
        $this->plan->mover($t, $destino, $d['posicion'] ?? null);

        return response()->json(['data' => $this->rutasJson($destino->sucursal_id, $destino->fecha->toDateString())]);
    }

    /** "Al día siguiente": sale de la ruta y no se vuelve a ofrecer para esta fecha. */
    public function posponer(Request $request, int $tarea): JsonResponse
    {
        $t = $this->tarea($request, $tarea);
        $ruta = $t->ruta;
        $this->plan->posponer($t);

        return response()->json(['data' => $this->rutasJson($ruta->sucursal_id, $ruta->fecha->toDateString())]);
    }

    public function reoptimizar(Request $request, int $ruta): JsonResponse
    {
        $r = $this->ruta($request, $ruta);
        $this->plan->reoptimizar($r);

        return response()->json(['data' => $this->rutaJson($r->fresh())]);
    }

    /** Bloquear (o desbloquear) una ruta: volver a optimizar no la toca. */
    public function bloquear(Request $request, int $ruta): JsonResponse
    {
        $r = $this->ruta($request, $ruta);
        $d = $request->validate(['bloqueada' => ['required', 'boolean']]);
        if ($r->publicada_en) {
            throw ValidationException::withMessages(['ruta' => 'La ruta ya está publicada.']);
        }
        $r->update(['bloqueada' => $d['bloqueada']]);

        return response()->json(['data' => $this->rutaJson($r->fresh())]);
    }

    /** "Publicar rutas": las de la fecha sin publicar (o las indicadas). */
    public function publicar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'], 'fecha' => ['sometimes', 'date_format:Y-m-d'],
            'ruta_ids' => ['sometimes', 'array'], 'ruta_ids.*' => ['integer'],
        ]);
        $fecha = $d['fecha'] ?? now()->setTimezone(PlanificadorRutas::ZONA)->toDateString();
        $rutas = Ruta::where('sucursal_id', $d['sucursal_id'])->whereDate('fecha', $fecha)->whereNull('publicada_en')
            ->when(isset($d['ruta_ids']), fn ($q) => $q->whereIn('id', $d['ruta_ids']))
            ->whereHas('tareas', fn ($q) => $q->where('estado', 'PENDIENTE'))->get();
        if ($rutas->isEmpty()) {
            throw ValidationException::withMessages(['ruta_ids' => 'No hay rutas para publicar.']);
        }
        $r = $this->plan->publicar($rutas);

        return response()->json(['data' => $this->rutasJson($d['sucursal_id'], $fecha) + ['publicadas' => $r['rutas'], 'avisos_whatsapp' => $r['avisos']]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function sucursalYFecha(Request $request): array
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer'], 'fecha' => ['sometimes', 'date_format:Y-m-d']]);

        return [(int) $d['sucursal_id'], $d['fecha'] ?? now()->setTimezone(PlanificadorRutas::ZONA)->toDateString()];
    }

    private function ruta(Request $request, int $id): Ruta
    {
        $r = Ruta::findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'ruta.planificar', $r->sucursal_id);

        return $r;
    }

    private function tarea(Request $request, int $id): Tarea
    {
        $t = Tarea::with('ruta')->where('tipo', 'ENTREGA')->whereNotNull('ruta_id')->findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'ruta.planificar', $t->ruta->sucursal_id);

        return $t;
    }

    private function rutasJson(int $s, string $fecha): array
    {
        $rutas = Ruta::with('user:id,name')->where('sucursal_id', $s)->whereDate('fecha', $fecha)->orderBy('id')->get();
        $lista = $rutas->values()->map(fn (Ruta $r, $i) => $this->rutaJson($r, $i));
        $fuera = $lista->sum(fn ($r) => $r['fuera_de_ventana']);

        return [
            'sucursal_id' => $s, 'fecha' => $fecha,
            'rutas' => $lista->all(),
            /** Aviso ámbar: "3 paradas no entran en su ventana". */
            'aviso' => $fuera ? ($fuera === 1 ? '1 parada no entra en su ventana' : "{$fuera} paradas no entran en su ventana") : null,
        ];
    }

    private function rutaJson(Ruta $r, int $color = 0): array
    {
        $tareas = Tarea::with('guia:id,numero,destinatario,total_piezas')->where('ruta_id', $r->id)->where('tipo', 'ENTREGA')->where('estado', '<>', 'CANCELADA')
            ->selectRaw('tarea.*, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng')->orderBy('orden')->get();
        $carga = $this->plan->carga($r);
        $v = $r->vehiculo_id ? DB::table('vehiculo')->where('id', $r->vehiculo_id)->first(['placa', 'capacidad_kg', 'capacidad_m3']) : null;
        $hora = fn ($raw) => $raw ? substr((string) $raw, 11, 5) : null;
        $salida = $this->plan->salida($r->fecha->toDateString());

        return [
            'id' => $r->id, 'color' => $color,
            'mensajero' => $r->user ? ['id' => $r->user->id, 'nombre' => $r->user->name] : null,
            'estado' => $r->estado, 'publicada' => (bool) $r->publicada_en, 'bloqueada' => (bool) $r->bloqueada,
            'paradas' => $tareas->count(),
            'km' => $r->distancia_km !== null ? (float) $r->distancia_km : null,
            'duracion_min' => $r->duracion_min,
            'salida' => $salida->format('H:i'),
            /** Hora estimada de fin. */
            'fin' => $r->duracion_min !== null ? $salida->copy()->addMinutes($r->duracion_min)->format('H:i') : null,
            'fuera_de_ventana' => $tareas->where('observaciones', 'FUERA_VENTANA')->count(),
            'carga' => $carga + ['capacidad_kg' => $v ? (float) $v->capacidad_kg : null, 'capacidad_m3' => $v ? (float) $v->capacidad_m3 : null],
            'vehiculo' => $v?->placa,
            'lista' => $tareas->map(fn (Tarea $t) => [
                'tarea_id' => $t->id, 'orden' => $t->orden, 'guia' => $t->guia?->numero, 'guia_id' => $t->guia_id,
                'destinatario' => $t->guia?->destinatario['nombre'] ?? null, 'direccion' => $t->guia?->destinatario['direccion'] ?? null,
                'piezas' => (int) ($t->guia?->total_piezas ?? 0),
                'lat' => (float) $t->lat, 'lng' => (float) $t->lng,
                'eta' => $hora($t->getRawOriginal('eta')),
                /** Ventana pedida por el remitente u horario habitual (ícono de reloj). */
                'ventana' => $t->getRawOriginal('ventana_desde') ? $hora($t->getRawOriginal('ventana_desde')).'–'.$hora($t->getRawOriginal('ventana_hasta')) : null,
                'fuera_de_ventana' => $t->observaciones === 'FUERA_VENTANA',
                'estado' => $t->estado,
            ])->values()->all(),
        ];
    }

    private function paradaJson(array $p): array
    {
        return [
            'guia_id' => $p['guia_id'], 'numero' => $p['numero'], 'zona_id' => $p['zona_id'], 'estado' => $p['estado'],
            'destinatario' => $p['destinatario'], 'direccion' => $p['direccion'], 'lat' => $p['lat'], 'lng' => $p['lng'],
            'piezas' => $p['piezas'], 'peso_kg' => round($p['kg'], 2), 'volumen_m3' => round($p['m3'], 3),
            'ventana' => $p['desde'] ? $p['desde']->format('H:i').'–'.$p['hasta']->format('H:i') : null,
        ];
    }
}
