<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\EventoTracking;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\Reclamo;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bandeja de excepciones (LOG-02 de la spec, consumida por las apps de StageADMIN/StageLOG): lo que
 * detecta el motor de reglas (ADM-16) más lo que se registra a mano. Admin, despachador y operador.
 *
 * Ciclo: ABIERTA → EN_GESTION (al asignar responsable) → CERRADA (al resolver). Resoluciones:
 * ENCONTRADA, REPROGRAMADA, RECLAMO (abre un reclamo ligado), PERDIDA, FALSA_ALARMA.
 */
#[Group('Excepciones (bandeja)', weight: 17)]
class ExcepcionController extends Controller
{
    public const RESOLUCIONES = [
        'ENCONTRADA' => 'La pieza apareció / se normalizó.',
        'REPROGRAMADA' => 'Se reprogramó la entrega.',
        'RECLAMO' => 'Se convierte en reclamo (queda ligado).',
        'PERDIDA' => 'Se declara la pieza perdida.',
        'FALSA_ALARMA' => 'No era una excepción real.',
    ];

    /** Tipo de reclamo según el tipo de excepción. */
    private const TIPO_RECLAMO = [
        'FALTANTE_MANIFIESTO' => 'FALTANTE', 'DANO' => 'DANO', 'RIESGO_SLA' => 'DEMORA', 'CAMBIO_NO_APLICADO' => 'DEMORA',
    ];

    #[QueryParameter('estado', type: 'string', description: 'ABIERTA, EN_GESTION, CERRADA o "pendientes" (default: ABIERTA + EN_GESTION).')]
    #[QueryParameter('tipo', type: 'string')]
    #[QueryParameter('severidad', type: 'string')]
    #[QueryParameter('sucursal_id', type: 'int')]
    #[QueryParameter('responsable_id', type: 'int', description: '0 = sin responsable.')]
    #[QueryParameter('q', type: 'string', description: 'Número de guía o código de pieza.')]
    #[QueryParameter('page', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'estado' => ['sometimes', Rule::in(['ABIERTA', 'EN_GESTION', 'CERRADA', 'pendientes'])],
            'tipo' => ['sometimes', Rule::in(array_keys(ReglaExcepcionController::TIPOS))],
            'severidad' => ['sometimes', Rule::in(['BAJA', 'MEDIA', 'ALTA'])],
            'sucursal_id' => ['sometimes', 'integer'],
            'responsable_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:40'],
        ]);
        $estado = $f['estado'] ?? 'pendientes';

        $pagina = Excepcion::with(['guia:id,numero,estado', 'pieza:id,codigo,estado', 'sucursal:id,abreviatura,name', 'responsable:id,name', 'regla:id,codigo', 'dispositivo.user:id,name'])
            ->when($estado === 'pendientes', fn ($q) => $q->where('estado', '<>', 'CERRADA'), fn ($q) => $q->where('estado', $estado))
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($f['severidad'] ?? null, fn ($q, $v) => $q->where('severidad', $v))
            ->when($f['sucursal_id'] ?? null, fn ($q, $v) => $q->where('sucursal_id', $v))
            // Roles por sucursal: solo las de sus sucursales (y las que no son de ninguna).
            ->when($this->sucursalesPermitidas($request, 'excepcion.gestionar'), fn ($q, $ids) => $q->where(fn ($w) => $w->whereIn('sucursal_id', $ids)->orWhereNull('sucursal_id')))
            ->when(isset($f['responsable_id']), fn ($q) => $f['responsable_id'] ? $q->where('responsable_id', $f['responsable_id']) : $q->whereNull('responsable_id'))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereHas('pieza', fn ($p) => $p->where('codigo', 'ilike', '%'.Str::upper($v).'%'))
                ->orWhereHas('guia', fn ($g) => $g->whereRaw('numero::text = ?', [ltrim(preg_replace('/\D/', '', $v), '0') ?: '0'])))
            )
            ->orderByRaw("case severidad when 'ALTA' then 1 when 'MEDIA' then 2 else 3 end")->orderBy('detectada_en')
            ->paginate(50);

        $ultimos = $this->ultimosEventos($pagina->getCollection()->pluck('pieza_id')->filter()->all());

        return response()->json([
            'data' => $pagina->getCollection()->map(fn (Excepcion $e) => $this->json($e, $ultimos[$e->pieza_id] ?? null)),
            'meta' => [
                'pagina' => $pagina->currentPage(), 'paginas' => $pagina->lastPage(), 'total' => $pagina->total(),
                'pendientes_por_severidad' => Excepcion::where('estado', '<>', 'CERRADA')->selectRaw('severidad, count(*) as n')
                    ->groupBy('severidad')->pluck('n', 'severidad'),
            ],
        ]);
    }

    /** Detalle: timeline completo de la pieza (eventos + lecturas), regla, notas y reclamo. */
    public function show(Excepcion $excepcion): JsonResponse
    {
        $this->exigirPermisoEnSucursal(request(), 'excepcion.gestionar', $excepcion->sucursal_id);
        $excepcion->load(['guia:id,numero,estado,destinatario', 'pieza:id,codigo,estado', 'sucursal:id,abreviatura,name', 'responsable:id,name',
            'regla', 'notas.user:id,name', 'reclamos:id,excepcion_id,numero,tipo,estado']);
        $ultimos = $this->ultimosEventos(array_filter([$excepcion->pieza_id]));

        return response()->json(['data' => [
            ...$this->json($excepcion, $ultimos[$excepcion->pieza_id] ?? null),
            'regla' => $excepcion->regla ? [
                'id' => $excepcion->regla->id, 'codigo' => $excepcion->regla->codigo, 'descripcion' => $excepcion->regla->descripcion,
                'condicion_texto' => ReglaExcepcionController::condicionTexto($excepcion->regla),
            ] : null,
            'timeline' => $this->timeline($excepcion),
            'notas' => $excepcion->notas->map(fn ($n) => ['id' => $n->id, 'texto' => $n->texto, 'autor' => $n->user?->name, 'creada_en' => $n->created_at?->toIso8601String()]),
            'reclamos' => $excepcion->reclamos->map->only(['id', 'numero', 'tipo', 'estado']),
            'resoluciones' => collect(self::RESOLUCIONES)->map(fn ($d, $c) => ['codigo' => $c, 'descripcion' => $d])->values(),
        ]]);
    }

    /** Registrar una excepción a mano (ej. faltante de un inventario, daño visto en el mostrador). */
    #[BodyParameter('tipo', type: 'string', description: 'Uno de los tipos de regla (GET /admin/reglas-excepcion → tipos).', required: true)]
    #[BodyParameter('severidad', type: '\'BAJA\'|\'MEDIA\'|\'ALTA\'', required: true)]
    #[BodyParameter('codigo_pieza', type: 'string|null', description: 'Código de la pieza (o numero_guia).')]
    #[BodyParameter('numero_guia', type: 'int|null')]
    #[BodyParameter('detalle', type: 'string', required: true)]
    #[BodyParameter('sucursal_id', type: 'int|null')]
    #[BodyParameter('responsable_id', type: 'int|null')]
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(ReglaExcepcionController::TIPOS))],
            'severidad' => ['required', Rule::in(['BAJA', 'MEDIA', 'ALTA'])],
            'codigo_pieza' => ['nullable', 'string', 'max:40', 'required_without:numero_guia'],
            'numero_guia' => ['nullable', 'integer'],
            'detalle' => ['required', 'string', 'max:1000'],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'responsable_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
        ]);

        $pieza = ! empty($d['codigo_pieza']) ? Pieza::where('codigo', Str::upper(trim($d['codigo_pieza'])))->first() : null;
        $guia = $pieza?->guia ?? (! empty($d['numero_guia']) ? Guia::where('numero', $d['numero_guia'])->first() : null);
        if (! $guia) {
            throw ValidationException::withMessages([! empty($d['codigo_pieza']) ? 'codigo_pieza' : 'numero_guia' => 'No existe esa pieza o guía.']);
        }
        $pieza ??= $guia->piezas()->orderBy('nro_pieza')->first();
        if ($pieza && Excepcion::where('pieza_id', $pieza->id)->where('tipo', $d['tipo'])->where('estado', '<>', 'CERRADA')->exists()) {
            throw ValidationException::withMessages(['tipo' => 'Esa pieza ya tiene una excepción abierta de ese tipo.']);
        }

        $e = Excepcion::create([
            'tipo' => $d['tipo'], 'severidad' => $d['severidad'], 'guia_id' => $guia->id, 'pieza_id' => $pieza?->id,
            'sucursal_id' => $d['sucursal_id'] ?? null, 'detalle' => $d['detalle'],
            'responsable_id' => $d['responsable_id'] ?? null, 'estado' => ! empty($d['responsable_id']) ? 'EN_GESTION' : 'ABIERTA',
            'detectada_en' => now(),
        ]);
        $this->anotar($e, $request->user(), 'Registrada a mano.');

        return $this->show($e)->setStatusCode(201);
    }

    /** Asignar responsable (pasa a EN_GESTION) o cambiar severidad/estado. */
    #[BodyParameter('responsable_id', type: 'int|null', description: 'null = quitar responsable.')]
    #[BodyParameter('estado', type: '\'ABIERTA\'|\'EN_GESTION\'')]
    #[BodyParameter('severidad', type: '\'BAJA\'|\'MEDIA\'|\'ALTA\'')]
    public function update(Request $request, Excepcion $excepcion): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'excepcion.gestionar', $excepcion->sucursal_id);
        $this->exigirAbierta($excepcion);
        $d = $request->validate([
            'responsable_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'estado' => ['sometimes', Rule::in(['ABIERTA', 'EN_GESTION'])],
            'severidad' => ['sometimes', Rule::in(['BAJA', 'MEDIA', 'ALTA'])],
        ]);
        if (array_key_exists('responsable_id', $d) && ! isset($d['estado'])) {
            $d['estado'] = $d['responsable_id'] ? 'EN_GESTION' : 'ABIERTA';
        }

        $cambios = collect($d)->filter(fn ($v, $k) => $excepcion->{$k} != $v);
        $excepcion->update($d);
        if ($cambios->isNotEmpty()) {
            $texto = $cambios->map(fn ($v, $k) => match ($k) {
                'responsable_id' => 'responsable: '.($v ? User::find($v)?->name : 'sin asignar'),
                default => "{$k}: {$v}",
            })->implode(', ');
            $this->anotar($excepcion, $request->user(), Str::ucfirst($texto).'.');
        }

        return $this->show($excepcion->fresh());
    }

    #[BodyParameter('texto', type: 'string', required: true)]
    public function nota(Request $request, Excepcion $excepcion): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'excepcion.gestionar', $excepcion->sucursal_id);
        $d = $request->validate(['texto' => ['required', 'string', 'max:2000']]);
        $this->anotar($excepcion, $request->user(), $d['texto']);

        return $this->show($excepcion->fresh())->setStatusCode(201);
    }

    /** Cierra la excepción. RECLAMO abre un reclamo ligado (tipo según la excepción). */
    #[BodyParameter('resolucion', type: '\'ENCONTRADA\'|\'REPROGRAMADA\'|\'RECLAMO\'|\'PERDIDA\'|\'FALSA_ALARMA\'', required: true)]
    #[BodyParameter('comentario', type: 'string|null', description: 'Obligatorio para PERDIDA y FALSA_ALARMA.')]
    #[BodyParameter('monto_reclamado', type: 'float|null', description: 'Solo RECLAMO.')]
    public function resolver(Request $request, Excepcion $excepcion): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'excepcion.gestionar', $excepcion->sucursal_id);
        $this->exigirAbierta($excepcion);
        $d = $request->validate([
            'resolucion' => ['required', Rule::in(array_keys(self::RESOLUCIONES))],
            'comentario' => ['nullable', 'string', 'max:2000', 'required_if:resolucion,PERDIDA,FALSA_ALARMA'],
            'monto_reclamado' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        if ($d['resolucion'] === 'RECLAMO' && ! $excepcion->guia_id) {
            throw ValidationException::withMessages(['resolucion' => 'La excepción no está ligada a una guía: no se puede abrir un reclamo.']);
        }

        DB::transaction(function () use ($excepcion, $d, $request) {
            if ($d['resolucion'] === 'RECLAMO') {
                $guia = Guia::findOrFail($excepcion->guia_id);
                // Numeración correlativa: se bloquea la tabla hasta el commit (FOR UPDATE no admite max()).
                DB::statement('LOCK TABLE reclamo IN SHARE ROW EXCLUSIVE MODE');
                Reclamo::create([
                    'numero' => (int) (DB::table('reclamo')->max('numero') ?? 0) + 1,
                    'guia_id' => $guia->id, 'cliente_id' => $guia->cliente_id,
                    'tipo' => self::TIPO_RECLAMO[$excepcion->tipo] ?? 'PERDIDA',
                    'descripcion' => $d['comentario'] ?? $excepcion->detalle ?? 'Desde la excepción #'.$excepcion->id,
                    'monto_reclamado' => $d['monto_reclamado'] ?? 0,
                    'tope_asegurado' => $guia->asegurado ? $guia->valor_declarado : null,
                    'plazo_respuesta' => Calendario::dia()->addDays(10),
                    'excepcion_id' => $excepcion->id, 'created_by' => $request->user()->id,
                ]);
            }
            $excepcion->update([
                'estado' => 'CERRADA', 'resolucion' => $d['resolucion'], 'cerrada_en' => now(),
                'responsable_id' => $excepcion->responsable_id ?? $request->user()->id,
            ]);
            $this->anotar($excepcion, $request->user(), 'Resuelta: '.$d['resolucion'].(! empty($d['comentario']) ? ' — '.$d['comentario'] : '').'.');
        });

        return $this->show($excepcion->fresh());
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    private function exigirAbierta(Excepcion $e): void
    {
        if ($e->estado === 'CERRADA') {
            throw ValidationException::withMessages(['excepcion' => 'La excepción ya está cerrada.']);
        }
    }

    private function anotar(Excepcion $e, ?User $user, string $texto): void
    {
        $e->notas()->create(['user_id' => $user?->id, 'texto' => $texto, 'created_at' => now()]);
    }

    /** @return array<string, object> último evento de cada pieza */
    private function ultimosEventos(array $piezaIds): array
    {
        if (! $piezaIds) {
            return [];
        }

        return collect(DB::select('select distinct on (pieza_id) pieza_id, estado, ocurrido_en from evento_tracking
            where pieza_id in ('.implode(',', array_fill(0, count($piezaIds), '?')).') and anula_evento_id is null
            order by pieza_id, ocurrido_en desc', array_values($piezaIds)))->keyBy('pieza_id')->all();
    }

    private function timeline(Excepcion $e): array
    {
        if (! $e->pieza_id) {
            return [];
        }
        $eventos = EventoTracking::where('pieza_id', $e->pieza_id)->with('user:id,name')->get()->map(fn ($ev) => [
            'tipo' => 'EVENTO', 'cuando' => $ev->ocurrido_en, 'estado' => $ev->estado, 'detalle' => $ev->descripcion, 'usuario' => $ev->user?->name,
        ]);
        $lecturas = Lectura::where('pieza_id', $e->pieza_id)->with('user:id,name')->get()->map(fn ($l) => [
            'tipo' => 'LECTURA', 'cuando' => $l->leido_en, 'estado' => null, 'detalle' => "{$l->tipo} ({$l->resultado})", 'usuario' => $l->user?->name,
        ]);

        return $eventos->concat($lecturas)->sortBy(fn ($x) => $x['cuando'])->values()
            ->map(fn ($x) => [...$x, 'cuando' => $x['cuando']?->toIso8601String()])->all();
    }

    /** Horas desde un instante escrito por la app ("de reloj": sin convertir de zona). */
    private function horasDesde(mixed $valor): ?int
    {
        return $valor ? (int) Carbon::parse(Carbon::parse($valor)->format('Y-m-d H:i:s'))->diffInHours(now()) : null;
    }

    private function json(Excepcion $e, ?object $ultimo): array
    {
        return [
            'id' => $e->id, 'tipo' => $e->tipo, 'severidad' => $e->severidad, 'estado' => $e->estado, 'resolucion' => $e->resolucion,
            'detalle' => $e->detalle,
            'guia' => $e->guia ? ['id' => $e->guia->id, 'numero' => $e->guia->numero, 'estado' => $e->guia->estado] : null,
            'pieza' => $e->pieza ? ['id' => $e->pieza->id, 'codigo' => $e->pieza->codigo, 'estado' => $e->pieza->estado] : null,
            'ultimo_evento' => $ultimo ? ['estado' => $ultimo->estado, 'ocurrido_en' => Carbon::parse($ultimo->ocurrido_en)->toIso8601String(), 'hace_horas' => $this->horasDesde($ultimo->ocurrido_en)] : null,
            'sucursal' => $e->sucursal ? ['id' => $e->sucursal->id, 'abreviatura' => $e->sucursal->abreviatura, 'nombre' => $e->sucursal->name] : null,
            'responsable' => $e->responsable ? ['id' => $e->responsable->id, 'nombre' => $e->responsable->name] : null,
            'regla_codigo' => $e->regla?->codigo,
            'manifiesto_id' => $e->manifiesto_id,
            'dispositivo' => $e->dispositivo ? ['id' => $e->dispositivo->id, 'modelo' => $e->dispositivo->modelo, 'usuario' => $e->dispositivo->user?->name] : null,
            'detectada_en' => $e->detectada_en?->toIso8601String(),
            'antiguedad_horas' => $this->horasDesde($e->detectada_en),
            'cerrada_en' => $e->cerrada_en?->toIso8601String(),
        ];
    }
}
