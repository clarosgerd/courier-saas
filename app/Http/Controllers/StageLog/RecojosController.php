<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\RecojoHorarioEspecial;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Log\PosicionesMensajero;
use App\Support\Log\RecojosLog;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageLOG · LOG-03 Recojos y asignación.
 *
 * Pestañas: Bolsa (publicados sin mensajero, incluidos los atrasados), Asignados, En curso,
 * Completados, Fallidos y Programados de hoy (recojos fijos del courier). Cada tarjeta trae cliente,
 * dirección con su punto, franja, bultos, minutos en bolsa y el horario especial (pedido pendiente,
 * que se aprueba o rechaza con `/admin/clientes/horarios-especiales/{id}/aprobar|rechazar`, o quién
 * autorizó el recojo fuera de las ventanas del cliente). Al lado, los mensajeros con jornada abierta,
 * su posición y su carga de recojos contra el límite de la empresa.
 *
 * Las franjas (`desde`/`hasta`, `fecha`) son hora de La Paz.
 */
#[Group('LOG-03 Recojos y asignación', weight: 3)]
class RecojosController extends Controller
{
    private const PESTANAS = [
        'bolsa' => ['PUBLICADA'], 'asignados' => ['ACEPTADA', 'ASIGNADA'], 'en_curso' => ['EN_CURSO'],
        'completados' => ['RECOGIDA'], 'fallidos' => ['FALLIDA'], 'programados_hoy' => null,
    ];

    public function __construct(private RecojosLog $recojos) {}

    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal (selector de la barra superior); obligatoria si `recojo.asignar` vale solo en varias sucursales.')]
    #[QueryParameter('tab', type: "'bolsa'|'asignados'|'en_curso'|'completados'|'fallidos'|'programados_hoy'", description: 'Default bolsa.')]
    #[QueryParameter('fecha', type: 'string', description: 'Día (Y-m-d, La Paz). Default hoy. La bolsa también muestra los atrasados.')]
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['sometimes', 'integer'], 'tab' => ['sometimes', Rule::in(array_keys(self::PESTANAS))],
            'fecha' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $s = $this->sucursalParaVista($request, 'recojo.asignar', $d['sucursal_id'] ?? null);
        $fecha = $d['fecha'] ?? now()->setTimezone('America/La_Paz')->toDateString();
        $tab = $d['tab'] ?? 'bolsa';
        $base = fn () => SolicitudRecojo::query()->when($s, fn (Builder $q) => $q->where('sucursal_id', $s));

        $lista = $this->pestana($base(), $tab, $fecha)->with(['cliente:id,codigo,nombre', 'guias:id,numero,total_piezas'])
            ->orderBy('ventana_desde')->orderBy('id')->limit(300)->get();
        $contadores = collect(self::PESTANAS)->map(fn ($_, $t) => $this->pestana($base(), $t, $fecha)->count());

        return response()->json(['data' => [
            'sucursal_id' => $s,
            'fecha' => $fecha,
            'tab' => $tab,
            'contadores' => $contadores,
            'recojos' => $this->tarjetas($lista),
            'mensajeros' => $this->mensajeros($s),
            'limite_por_mensajero' => $this->recojos->limite(),
            'radio_metros' => $this->recojos->radio(),
        ]]);
    }

    /** Asignar (o reasignar) a un mensajero: le llega como tarea RECOJO. */
    public function asignar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->recojo($request, $recojo);
        $d = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $this->recojos->asignar($r, User::findOrFail($d['user_id']), $request->user());

        return $this->tarjeta($r);
    }

    /** Sacarlo al mensajero: vuelve a la bolsa. */
    public function desasignar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->recojo($request, $recojo);
        $this->recojos->desasignar($r);

        return $this->tarjeta($r);
    }

    /**
     * Asignación automática por cercanía: los de la bolsa del día (o los elegidos), por franja, al
     * mensajero con jornada abierta y señal más cercano, dentro del radio y con lugar.
     */
    public function automatica(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            /** Solo estos recojos (de la bolsa). Sin la lista, toda la bolsa hasta hoy. */
            'recojos' => ['sometimes', 'array', 'max:300'], 'recojos.*' => ['integer'],
        ]);
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();
        $recojos = SolicitudRecojo::where('sucursal_id', $d['sucursal_id'])->where('estado', 'PUBLICADA')
            ->when(isset($d['recojos']), fn ($q) => $q->whereIn('id', $d['recojos']),
                fn ($q) => $q->whereRaw("(ventana_desde AT TIME ZONE 'America/La_Paz')::date <= ?", [$hoy]))
            ->orderBy('ventana_desde')->orderBy('id')->get();

        $resultado = $this->recojos->automatica($recojos, $this->filasMensajeros($d['sucursal_id']), $request->user());

        return response()->json(['data' => [...$resultado, 'radio_metros' => $this->recojos->radio(), 'limite_por_mensajero' => $this->recojos->limite()]]);
    }

    /**
     * Recojo pedido por WhatsApp o por teléfono: remitente por carnet (o alta con nombre y celular),
     * dirección de recojo, franja (hora de La Paz) y `guia_asistida` (default true): el mensajero ve el
     * chip "Guía asistida" y llena la guía en el momento (MSG-13). Queda en la bolsa.
     */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'remitente' => ['required', 'array'], 'remitente.documento' => ['required', 'string', 'max:20'],
            'remitente.nombre' => ['nullable', 'string', 'max:150'], 'remitente.celular' => ['nullable', 'string', 'max:20'],
            'direccion' => ['required', 'array'], 'direccion.ciudad_id' => ['required', 'integer', Rule::exists('ciudad', 'id')],
            'direccion.calle' => ['required', 'string', 'max:200'], 'direccion.referencia' => ['nullable', 'string', 'max:300'],
            'direccion.zona' => ['nullable', 'string', 'max:100'],
            'direccion.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:direccion.lng'],
            'direccion.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:direccion.lat'],
            'fecha' => ['required', 'date_format:Y-m-d'], 'desde' => ['required', 'date_format:H:i'], 'hasta' => ['required', 'date_format:H:i', 'after:desde'],
            'piezas_estimadas' => ['nullable', 'integer', 'min:1', 'max:999'], 'observaciones' => ['nullable', 'string', 'max:500'],
            'guia_asistida' => ['sometimes', 'boolean'],
        ]);
        $this->exigirPermisoEnSucursal($request, 'recojo.asignar', (int) $d['sucursal_id']);
        if ("{$d['fecha']} {$d['hasta']}" <= now()->setTimezone('America/La_Paz')->format('Y-m-d H:i')) {
            abort(response()->json(['message' => 'Esa franja ya pasó.', 'errors' => ['hasta' => ['Esa franja ya pasó.']]], 422));
        }
        $r = $this->recojos->crearPorTelefono($d, $request->user());

        return $this->tarjeta($r, 201);
    }

    /** Otra franja; uno fallido se reprograma como un recojo nuevo con las mismas guías. */
    public function reprogramar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->recojo($request, $recojo);
        $d = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'], 'desde' => ['required', 'date_format:H:i'], 'hasta' => ['required', 'date_format:H:i', 'after:desde'],
        ]);
        if ("{$d['fecha']} {$d['hasta']}" <= now()->setTimezone('America/La_Paz')->format('Y-m-d H:i')) {
            abort(response()->json(['message' => 'Esa franja ya pasó.', 'errors' => ['hasta' => ['Esa franja ya pasó.']]], 422));
        }
        $nuevo = $this->recojos->reprogramar($r, "{$d['fecha']} {$d['desde']}:00", "{$d['fecha']} {$d['hasta']}:00", $request->user());

        return $this->tarjeta($nuevo, $nuevo->id !== $r->id ? 201 : 200);
    }

    /** Cancelar con motivo: las guías del recojo vuelven a borrador. */
    public function cancelar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->recojo($request, $recojo);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);
        $this->recojos->cancelar($r, $request->user(), $d['motivo'], "Recojo cancelado por la empresa: {$d['motivo']}");

        return $this->tarjeta($r);
    }

    /** Genera los recojos fijos de los clientes (ventanas FIJO) del día que falten. También corre solo a las 05:00. */
    public function programados(Request $request): JsonResponse
    {
        $d = $request->validate(['fecha' => ['sometimes', 'date_format:Y-m-d']]);
        $fecha = $d['fecha'] ?? now()->setTimezone('America/La_Paz')->toDateString();

        return response()->json(['data' => ['fecha' => $fecha, 'generados' => $this->recojos->generarProgramados($fecha)]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function pestana(Builder $q, string $tab, string $fecha): Builder
    {
        $dia = "(ventana_desde AT TIME ZONE 'America/La_Paz')::date";

        return match ($tab) {
            'bolsa' => $q->where('estado', 'PUBLICADA')->whereRaw("{$dia} <= ?", [$fecha]),
            'programados_hoy' => $q->where('origen', 'PROGRAMADO')->whereRaw("{$dia} = ?", [$fecha]),
            default => $q->whereIn('estado', self::PESTANAS[$tab])->whereRaw("{$dia} = ?", [$fecha]),
        };
    }

    private function recojo(Request $request, int $id): SolicitudRecojo
    {
        $r = SolicitudRecojo::findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'recojo.asignar', $r->sucursal_id);

        return $r;
    }

    private function tarjeta(SolicitudRecojo $r, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->tarjetas(collect([$r->fresh(['cliente:id,codigo,nombre', 'guias:id,numero,total_piezas'])]))[0]], $status);
    }

    /** @param Collection<int, SolicitudRecojo> $lista */
    private function tarjetas($lista): array
    {
        $ids = $lista->pluck('id');
        $direcciones = DB::table('direccion')->whereIn('id', $lista->pluck('direccion_id'))
            ->selectRaw('id, alias, calle, numero, zona_barrio, referencia, contacto_sitio, celular_sitio, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng')
            ->get()->keyBy('id');
        $tareas = Tarea::with('user:id,name')->whereIn('solicitud_id', $ids)->where('tipo', 'RECOJO')->orderBy('id')->get()->keyBy('solicitud_id');
        $especiales = RecojoHorarioEspecial::whereIn('solicitud_id', $ids)->orderBy('id')->get()->keyBy('solicitud_id');
        $usuarios = User::whereIn('id', $lista->pluck('fuera_ventana_autorizado_por')->merge($lista->pluck('cancelada_por'))->filter()->unique())->pluck('name', 'id');
        $ahora = now()->setTimezone('America/La_Paz')->format('Y-m-d H:i');

        return $lista->map(function (SolicitudRecojo $r) use ($direcciones, $tareas, $especiales, $usuarios, $ahora) {
            $dir = $direcciones[$r->direccion_id] ?? null;
            $tarea = $tareas[$r->id] ?? null;
            $esp = $especiales[$r->id] ?? null;
            $hasta = substr((string) $r->getRawOriginal('ventana_hasta'), 0, 16);

            return [
                'id' => $r->id,
                'estado' => $r->estado,
                'origen' => $r->origen,
                /** Chip "Guía asistida": el mensajero llena la guía en el momento (MSG-13). */
                'guia_asistida' => (bool) $r->guia_asistida,
                'cliente' => $r->cliente ? ['id' => $r->cliente->id, 'codigo' => $r->cliente->codigo, 'nombre' => $r->cliente->nombre] : null,
                'direccion' => $dir ? [
                    'id' => $dir->id, 'alias' => $dir->alias, 'texto' => trim($dir->calle.' '.$dir->numero), 'zona' => $dir->zona_barrio,
                    'referencia' => $dir->referencia, 'contacto' => $dir->contacto_sitio, 'celular' => $dir->celular_sitio,
                    'lat' => $dir->lat !== null ? (float) $dir->lat : null, 'lng' => $dir->lng !== null ? (float) $dir->lng : null,
                ] : null,
                'desde' => substr((string) $r->getRawOriginal('ventana_desde'), 0, 16),
                'hasta' => $hasta,
                /** Activo y con la franja ya vencida. */
                'atrasado' => in_array($r->estado, RecojosLog::ACTIVOS, true) && $hasta < $ahora,
                'bultos' => $r->guias->isNotEmpty() ? (int) $r->guias->sum('total_piezas') : $r->piezas_estimadas,
                'guias' => $r->guias->map(fn ($g) => ['id' => $g->id, 'numero' => $g->numero])->values(),
                'observaciones' => $r->observaciones,
                'minutos_en_bolsa' => RecojosLog::minutosEnBolsa($r),
                /** Quién lo tiene (o lo hizo); una tarea cancelada no cuenta. */
                'mensajero' => $tarea?->user && $tarea->estado !== 'CANCELADA' ? ['id' => $tarea->user->id, 'nombre' => $tarea->user->name] : null,
                'tarea' => $tarea ? ['id' => $tarea->id, 'estado' => $tarea->estado, 'observaciones' => $tarea->observaciones] : null,
                /** Pedido de horario especial del cliente (el último) y quién autorizó la franja fuera de sus ventanas. */
                'horario_especial' => [
                    'pedido' => $esp ? ['id' => $esp->id, 'estado' => $esp->estado, 'desde' => substr((string) $esp->getRawOriginal('desde'), 0, 16),
                        'hasta' => substr((string) $esp->getRawOriginal('hasta'), 0, 16), 'motivo' => $esp->motivo] : null,
                    'autorizado_por' => $r->fuera_ventana_autorizado_por ? $usuarios[$r->fuera_ventana_autorizado_por] ?? null : null,
                ],
                'cancelacion' => $r->estado === 'CANCELADA' && $r->cancelada_motivo
                    ? ['motivo' => $r->cancelada_motivo, 'por' => $usuarios[$r->cancelada_por] ?? null] : null,
                'acciones' => [
                    'asignar' => in_array($r->estado, RecojosLog::ACTIVOS, true),
                    'desasignar' => in_array($r->estado, ['ACEPTADA', 'ASIGNADA'], true),
                    'reprogramar' => in_array($r->estado, [...RecojosLog::ACTIVOS, 'FALLIDA'], true),
                    'cancelar' => in_array($r->estado, RecojosLog::ACTIVOS, true),
                ],
            ];
        })->values()->all();
    }

    /** Mensajeros con jornada abierta en la sucursal: posición, estado y carga de recojos. */
    private function mensajeros(?int $s): array
    {
        $filas = $this->filasMensajeros($s);
        $carga = $this->recojos->carga($filas->pluck('id')->all());

        return $filas->map(fn ($m) => [
            'id' => $m->id, 'nombre' => $m->name, 'celular' => $m->phone, 'sucursal_id' => $m->sucursal_id,
            'posicion' => PosicionesMensajero::estado($m),
            'recojos_activos' => $carga[$m->id] ?? 0,
        ])->values()->all();
    }

    private function filasMensajeros(?int $s)
    {
        return DB::table('jornada')->join('users', 'users.id', '=', 'jornada.user_id')->where('jornada.estado', 'ABIERTA')
            ->where('users.is_active', true)->when($s, fn ($q) => $q->where('jornada.sucursal_id', $s))
            ->selectRaw('users.id, users.name, users.phone, jornada.sucursal_id, '.PosicionesMensajero::COLUMNAS)
            ->orderBy('users.name')->get();
    }
}
