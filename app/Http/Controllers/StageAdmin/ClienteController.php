<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\Reclamo;
use App\Models\TipoCliente;
use App\Models\VentanaRecojo;
use App\Support\Calendario\Calendario;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * StageADMIN · ADM-10 Clientes (solo admin).
 *
 * - Lista y bandeja de "Solicitudes de alta" (`?estado=PENDIENTE`): las altas desde StageCLI que
 *   requieren aprobación (corporativos, o personas si la empresa lo configuró en ADM-02).
 *   Aprobar o rechazar avisa al cliente por WhatsApp (plantillas `cliente_aprobado` /
 *   `cliente_rechazado`, si tiene celular).
 * - Altas hechas acá quedan activas al instante (`canal_alta = ADMIN`, ver `Cliente::booted`).
 * - Persona: la llave es el documento (CI); corporativo: el NIT. Ambos únicos (también en la base).
 * - Saldo = suma de `cuenta_corriente_mov` (positivo = deuda). Vencido = cargos con vencimiento
 *   pasado, menos lo abonado.
 */
#[Group('ADM-10 Clientes', weight: 10)]
class ClienteController extends Controller
{
    public const ESTADOS = ['PENDIENTE', 'ACTIVO', 'RECHAZADO', 'BLOQUEADO', 'INACTIVO'];

    public const MODALIDADES = ['PREPAGO', 'COLLECT', 'COD', 'CREDITO'];

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'estado' => ['sometimes', Rule::in(self::ESTADOS)],
            'tipo_persona' => ['sometimes', Rule::in(['NATURAL', 'CORPORATIVO'])],
            'modalidad_pago' => ['sometimes', Rule::in(self::MODALIDADES)],
            'sucursal_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);

        $pagina = Cliente::with('tipoCliente:id,codigo,descripcion')
            ->withSum('movimientos as saldo', 'importe')
            ->withMax('guias as ultimo_envio', 'created_at')
            ->when($filtros['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($filtros['tipo_persona'] ?? null, fn ($q, $t) => $q->where('tipo_persona', $t))
            ->when($filtros['modalidad_pago'] ?? null, fn ($q, $m) => $q->where('modalidad_pago', $m))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w
                ->where('nombre', 'ilike', "%{$texto}%")->orWhere('razon_social', 'ilike', "%{$texto}%")
                ->orWhere('codigo', 'ilike', "%{$texto}%")->orWhere('nro_documento', 'ilike', "%{$texto}%")->orWhere('nit', 'ilike', "%{$texto}%")))
            ->when(($filtros['estado'] ?? null) === 'PENDIENTE', fn ($q) => $q->orderBy('created_at'), fn ($q) => $q->orderBy('nombre'))
            ->paginate(50);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Cliente $c) => $this->resumen($c)),
            'meta' => [
                'current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total(),
                'pendientes' => Cliente::where('estado', 'PENDIENTE')->count(),
                'tipos_cliente' => TipoCliente::orderBy('descripcion')->get(['id', 'codigo', 'descripcion', 'permite_credito']),
            ],
        ]);
    }

    public function show(Cliente $cliente): JsonResponse
    {
        return response()->json(['data' => $this->ficha($cliente)]);
    }

    /** Alta desde StageADMIN: queda ACTIVA al instante. */
    #[BodyParameter('tipo_persona', type: '\'NATURAL\'|\'CORPORATIVO\'', required: true)]
    #[BodyParameter('nombre', type: 'string', required: true)]
    #[BodyParameter('codigo', type: 'string|null', description: 'Si no viene, se genera CLI-000001.')]
    #[BodyParameter('razon_social', type: 'string|null', description: 'Obligatorio para CORPORATIVO.')]
    #[BodyParameter('nit', type: 'string|null', description: 'Obligatorio y único para CORPORATIVO.')]
    #[BodyParameter('tipo_documento_codigo', type: 'string|null', description: 'CI, NIT, PAS, CEX. Obligatorio para NATURAL.')]
    #[BodyParameter('nro_documento', type: 'string|null', description: 'Obligatorio y único para NATURAL.')]
    #[BodyParameter('complemento_doc', type: 'string|null')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('celular', type: 'string|null')]
    #[BodyParameter('tipo_cliente_id', type: 'int|null')]
    #[BodyParameter('tarifario_id', type: 'int|null', description: 'Tarifa especial del cliente.')]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', description: 'CREDITO exige límite y días, y un tipo de cliente que lo permita.')]
    #[BodyParameter('limite_credito', type: 'float')]
    #[BodyParameter('dias_credito', type: 'int')]
    #[BodyParameter('expedidor_conocido', type: 'bool')]
    #[BodyParameter('expedidor_conocido_vence', type: 'string|null', description: 'Fecha (YYYY-MM-DD); obligatoria si expedidor_conocido es true.')]
    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);

        $cliente = Cliente::create($datos + ['canal_alta' => 'ADMIN', 'aprobado_por' => $request->user()->id]);
        if (! $cliente->codigo) {
            $cliente->update(['codigo' => 'CLI-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT)]);
        }

        return response()->json(['data' => $this->ficha($cliente->fresh())], 201);
    }

    /** Datos, facturación, crédito, tarifa especial y seguridad aérea (parcial). El estado va por sus acciones. */
    #[BodyParameter('tipo_persona', type: '\'NATURAL\'|\'CORPORATIVO\'')]
    #[BodyParameter('nombre', type: 'string')]
    #[BodyParameter('codigo', type: 'string|null', description: 'Si no viene, se genera CLI-000001.')]
    #[BodyParameter('razon_social', type: 'string|null', description: 'Obligatorio para CORPORATIVO.')]
    #[BodyParameter('nit', type: 'string|null', description: 'Obligatorio y único para CORPORATIVO.')]
    #[BodyParameter('tipo_documento_codigo', type: 'string|null', description: 'CI, NIT, PAS, CEX. Obligatorio para NATURAL.')]
    #[BodyParameter('nro_documento', type: 'string|null', description: 'Obligatorio y único para NATURAL.')]
    #[BodyParameter('complemento_doc', type: 'string|null')]
    #[BodyParameter('email', type: 'string|null')]
    #[BodyParameter('celular', type: 'string|null')]
    #[BodyParameter('tipo_cliente_id', type: 'int|null')]
    #[BodyParameter('tarifario_id', type: 'int|null', description: 'Tarifa especial del cliente.')]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', description: 'CREDITO exige límite y días, y un tipo de cliente que lo permita.')]
    #[BodyParameter('limite_credito', type: 'float')]
    #[BodyParameter('dias_credito', type: 'int')]
    #[BodyParameter('expedidor_conocido', type: 'bool')]
    #[BodyParameter('expedidor_conocido_vence', type: 'string|null', description: 'Fecha (YYYY-MM-DD); obligatoria si expedidor_conocido es true.')]
    public function update(Request $request, Cliente $cliente): JsonResponse
    {
        $cliente->update($this->validar($request, $cliente));

        return response()->json(['data' => $this->ficha($cliente->fresh())]);
    }

    /** Aprobar una solicitud de alta, opcionalmente con tipo de cliente, tarifa y crédito. */
    #[BodyParameter('tipo_cliente_id', type: 'int|null')]
    #[BodyParameter('tarifario_id', type: 'int|null', description: 'Tarifa especial del cliente.')]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', description: 'CREDITO exige límite y días, y un tipo de cliente que lo permita.')]
    #[BodyParameter('limite_credito', type: 'float')]
    #[BodyParameter('dias_credito', type: 'int')]
    public function aprobar(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirEstado($cliente, 'PENDIENTE', 'Solo se aprueban solicitudes pendientes.');
        $datos = $this->validar($request, $cliente, soloComerciales: true);

        $cliente->update($datos + ['estado' => 'ACTIVO', 'aprobado_por' => $request->user()->id, 'aprobado_en' => now(), 'motivo_rechazo' => null]);
        $this->avisar($cliente, 'plantilla_cliente_aprobado', [$cliente->nombre, (string) tenant('name')]);

        return response()->json(['data' => $this->ficha($cliente->fresh())]);
    }

    public function rechazar(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirEstado($cliente, 'PENDIENTE', 'Solo se rechazan solicitudes pendientes.');
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        $cliente->update(['estado' => 'RECHAZADO', 'motivo_rechazo' => $datos['motivo'], 'aprobado_por' => $request->user()->id, 'aprobado_en' => now()]);
        $this->avisar($cliente, 'plantilla_cliente_rechazado', [$cliente->nombre, (string) tenant('name'), $datos['motivo']]);

        return response()->json(['data' => $this->ficha($cliente->fresh())]);
    }

    /** Bloqueo manual (ej. deuda vencida): no puede generar envíos nuevos hasta desbloquearlo. */
    public function bloquear(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirEstado($cliente, 'ACTIVO', 'Solo se bloquea un cliente activo.');
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        $cliente->update(['estado' => 'BLOQUEADO']);
        activity()->performedOn($cliente)->causedBy($request->user())->event('bloqueado')->log($datos['motivo']);

        return response()->json(['data' => $this->ficha($cliente->fresh())]);
    }

    public function desbloquear(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirEstado($cliente, 'BLOQUEADO', 'El cliente no está bloqueado.');
        $cliente->update(['estado' => 'ACTIVO']);

        return response()->json(['data' => $this->ficha($cliente->fresh())]);
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    private function validar(Request $request, ?Cliente $cliente = null, bool $soloComerciales = false): array
    {
        $tipo = $request->input('tipo_persona', $cliente?->tipo_persona);
        $req = $cliente ? 'sometimes' : 'required';

        $comerciales = [
            'tipo_cliente_id' => ['sometimes', 'nullable', Rule::exists('tipo_cliente', 'id')],
            'tarifario_id' => ['sometimes', 'nullable', Rule::exists('tarifario', 'id')],
            // Sucursal que lo atiende: de ahí es su cuenta corriente (NULL = de toda la empresa).
            'sucursal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')],
            'modalidad_pago' => ['sometimes', Rule::in(self::MODALIDADES)],
            'limite_credito' => ['sometimes', 'numeric', 'min:0', 'max:9999999999'],
            'dias_credito' => ['sometimes', 'integer', 'min:0', 'max:365'],
        ];
        $reglas = $soloComerciales ? $comerciales : $comerciales + [
            'tipo_persona' => [$req, Rule::in(['NATURAL', 'CORPORATIVO'])],
            'codigo' => ['sometimes', 'nullable', 'string', 'max:20', Rule::unique('cliente', 'codigo')->ignore($cliente?->id)],
            'nombre' => [$req, 'string', 'max:150'],
            'razon_social' => [Rule::requiredIf(! $cliente && $tipo === 'CORPORATIVO'), 'nullable', 'string', 'max:200'],
            'nit' => [Rule::requiredIf(! $cliente && $tipo === 'CORPORATIVO'), 'nullable', 'string', 'max:20',
                Rule::unique('cliente', 'nit')->where('tipo_persona', 'CORPORATIVO')->whereNull('deleted_at')->ignore($cliente?->id)],
            'tipo_documento_codigo' => [Rule::requiredIf(! $cliente && $tipo === 'NATURAL'), 'nullable', Rule::exists('tipo_documento', 'codigo')],
            'nro_documento' => [Rule::requiredIf(! $cliente && $tipo === 'NATURAL'), 'nullable', 'string', 'max:20',
                Rule::unique('cliente', 'nro_documento')->where('tipo_persona', 'NATURAL')->whereNull('deleted_at')
                    ->where('tipo_documento_codigo', $request->input('tipo_documento_codigo', $cliente?->tipo_documento_codigo))
                    ->where(fn ($q) => ($c = $request->input('complemento_doc', $cliente?->complemento_doc)) ? $q->where('complemento_doc', $c) : $q->whereNull('complemento_doc'))
                    ->ignore($cliente?->id)],
            'complemento_doc' => ['sometimes', 'nullable', 'string', 'max:5'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'celular' => ['sometimes', 'nullable', 'string', 'max:20'],
            'expedidor_conocido' => ['sometimes', 'boolean'],
            // Sin `sometimes`: tiene que evaluarse aunque no venga, si se marca expedidor conocido.
            'expedidor_conocido_vence' => ['nullable', 'date', 'required_if_accepted:expedidor_conocido'],
        ];

        $validator = validator($request->all(), $reglas, [
            'nit.unique' => 'Ya hay un cliente corporativo con ese NIT.',
            'nro_documento.unique' => 'Ya hay un cliente con ese documento.',
            'expedidor_conocido_vence.required_if_accepted' => 'Indicá hasta cuándo vale el registro de expedidor conocido.',
        ], ['tipo_documento_codigo' => 'tipo de documento', 'nro_documento' => 'número de documento']);

        // Crédito: necesita límite y plazo, y un tipo de cliente que lo permita.
        $validator->after(function (Validator $v) use ($request, $cliente) {
            if ($request->input('modalidad_pago', $cliente?->modalidad_pago) !== 'CREDITO') {
                return;
            }
            if ((float) $request->input('limite_credito', $cliente?->limite_credito) <= 0 || (int) $request->input('dias_credito', $cliente?->dias_credito) <= 0) {
                $v->errors()->add('limite_credito', 'Para pagar a crédito, indicá el límite y los días de crédito.');
            }
            $tipoCliente = TipoCliente::find($request->input('tipo_cliente_id', $cliente?->tipo_cliente_id));
            if ($tipoCliente && ! $tipoCliente->permite_credito) {
                $v->errors()->add('modalidad_pago', "El tipo de cliente «{$tipoCliente->descripcion}» no permite crédito.");
            }
        });

        $datos = $validator->validate();
        if (isset($datos['nit'])) {
            $datos['nit'] = Str::upper(trim($datos['nit']));
        }

        return $datos;
    }

    private function exigirEstado(Cliente $cliente, string $estado, string $mensaje): void
    {
        if ($cliente->estado !== $estado) {
            throw ValidationException::withMessages(['estado' => $mensaje]);
        }
    }

    /** WhatsApp al cliente, si tiene celular. En cola: si Meta falla, la decisión ya quedó guardada. */
    private function avisar(Cliente $cliente, string $plantilla, array $parametros): void
    {
        if ($cliente->celular) {
            SendWhatsAppPlantilla::dispatch($cliente->celular, $plantilla, $parametros);
        }
    }

    private function saldos(Cliente $cliente): array
    {
        $saldo = (float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->sum('importe');
        $cargosVencidos = (float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->where('importe', '>', 0)
            ->whereNotNull('vence_en')->where('vence_en', '<', Calendario::hoy())->sum('importe');
        $abonos = (float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->where('importe', '<', 0)->sum('importe');

        return [
            'saldo' => round($saldo, 2),
            'vencido' => round(max(0, $cargosVencidos + $abonos), 2),
            'disponible' => $cliente->modalidad_pago === 'CREDITO' ? round(max(0, (float) $cliente->limite_credito - $saldo), 2) : null,
        ];
    }

    private function resumen(Cliente $c): array
    {
        return [
            'id' => $c->id,
            'codigo' => $c->codigo,
            'tipo_persona' => $c->tipo_persona,
            'nombre' => $c->nombre,
            'razon_social' => $c->razon_social,
            'documento' => $c->tipo_persona === 'CORPORATIVO' ? ($c->nit ? "NIT {$c->nit}" : null)
                : ($c->nro_documento ? trim("{$c->tipo_documento_codigo} {$c->nro_documento}".($c->complemento_doc ? "-{$c->complemento_doc}" : '')) : null),
            'tipo_cliente' => $c->tipoCliente ? ['id' => $c->tipoCliente->id, 'descripcion' => $c->tipoCliente->descripcion] : null,
            'modalidad_pago' => $c->modalidad_pago,
            'sucursal_id' => $c->sucursal_id,
            'saldo' => round((float) ($c->saldo ?? 0), 2),
            'estado' => $c->estado,
            'canal_alta' => $c->canal_alta,
            'celular' => $c->celular,
            'ultimo_envio' => $c->ultimo_envio ? Carbon::parse($c->ultimo_envio)->toIso8601String() : null,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    private function ficha(Cliente $cliente): array
    {
        $cliente->load(['tipoCliente:id,codigo,descripcion,permite_credito', 'tarifario:id,nombre', 'aprobadoPor:id,name'])
            ->loadSum('movimientos as saldo', 'importe')->loadMax('guias as ultimo_envio', 'created_at');
        $corporativo = $cliente->tipo_persona === 'CORPORATIVO';

        return [
            ...$this->resumen($cliente),
            'datos' => $cliente->only(['nombre', 'tipo_documento_codigo', 'nro_documento', 'complemento_doc', 'email', 'celular']),
            'facturacion' => $cliente->only(['razon_social', 'nit', 'email']),
            'credito' => [
                'modalidad_pago' => $cliente->modalidad_pago,
                'limite_credito' => (float) $cliente->limite_credito,
                'dias_credito' => $cliente->dias_credito,
                ...$this->saldos($cliente),
                'bloqueado' => $cliente->estado === 'BLOQUEADO',
            ],
            'tarifa_especial' => $cliente->tarifario ? ['id' => $cliente->tarifario->id, 'nombre' => $cliente->tarifario->nombre] : null,
            'seguridad_aerea' => [
                'expedidor_conocido' => (bool) $cliente->expedidor_conocido,
                'vence' => $cliente->expedidor_conocido_vence?->toDateString(),
                'vigente' => $cliente->expedidor_conocido && (! $cliente->expedidor_conocido_vence || $cliente->expedidor_conocido_vence->gte(Calendario::dia())),
            ],
            'alta' => [
                'canal' => $cliente->canal_alta,
                'aprobado_por' => $cliente->aprobadoPor?->name,
                'aprobado_en' => $cliente->aprobado_en?->toIso8601String(),
                'motivo_rechazo' => $cliente->motivo_rechazo,
            ],
            // Corporativo: direcciones, destinatarios y cuenta corriente son del NIT; los usuarios son sus empleados.
            'usuarios' => $corporativo ? $cliente->clienteUsuarios()->orderBy('nombre')->get()->map(fn ($u) => [
                ...$u->only(['id', 'nombre', 'tipo_documento_codigo', 'nro_documento', 'celular', 'area', 'puede_credito', 'es_admin', 'activo']),
                'envios' => Guia::where('cliente_usuario_id', $u->id)->count(),
            ])->values() : [],
            'direcciones' => Direccion::with('ciudad:id,nombre')->where('cliente_id', $cliente->id)->orderByDesc('predeterminada')->get()
                ->map(fn ($d) => [...$d->only(['id', 'alias', 'calle', 'numero', 'zona_barrio', 'referencia', 'predeterminada', 'sirve_recojo']), 'ciudad' => $d->ciudad?->nombre])->values(),
            'ventanas_recojo' => VentanaRecojo::with(['direccion:id,alias,calle', 'user:id,name'])->where('cliente_id', $cliente->id)->orderByDesc('activa')->orderBy('hora_desde')->get()
                ->map(fn (VentanaRecojo $v) => ClienteDependientesController::ventanaJson($v))->values(),
            'envios' => Guia::where('cliente_id', $cliente->id)->latest()->limit(20)->get(['id', 'numero', 'estado', 'importe_total', 'created_at'])
                ->map(fn ($g) => ['id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado, 'importe_total' => (float) $g->importe_total, 'fecha' => $g->created_at?->toIso8601String()])->values(),
            'reclamos' => Reclamo::where('cliente_id', $cliente->id)->latest('id')->limit(20)->get(['id', 'numero', 'tipo', 'estado', 'monto_reclamado', 'plazo_respuesta'])
                ->map(fn ($r) => [...$r->only(['id', 'numero', 'tipo', 'estado']), 'monto_reclamado' => (float) $r->monto_reclamado, 'plazo_respuesta' => $r->plazo_respuesta?->toDateString()])->values(),
            'ultimo_cambio' => UltimoCambio::de($cliente),
        ];
    }
}
