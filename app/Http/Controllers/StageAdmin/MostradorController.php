<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Http\Controllers\Controller;
use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contacto;
use App\Models\EventoTracking;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TipoEmbalaje;
use App\Support\Envios\ReglasTransporte;
use App\Support\Facturacion\NotasCredito;
use App\Support\Pagos\Cupones;
use App\Support\Pagos\SaldoFavor;
use App\Support\ParametrosEmpresa;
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
 * StageADMIN · ADM-20/21 Mostrador (admin, operador, cajero): atención al público en la sucursal.
 *
 * La sucursal de trabajo es la del usuario: si tiene una sola, esa; si tiene varias o ninguna
 * (= todas), la app manda `sucursal_id` (y tiene que ser una de las suyas).
 *
 * - Admisión (ADM-20): buscar/dar de alta al remitente, sus destinatarios, cotizar, admitir y
 *   cobrar. La etiqueta se genera en cola: `GET /api/shipments/{guia}/label`.
 * - Caja del día: lo cobrado por el usuario en mostrador desde su último cierre; "cerrar caja"
 *   declara un arqueo que confirma un cajero (`POST /api/arqueos/{id}/confirmar`).
 * - Entrega en ventanilla (ADM-21): buscar guías para retiro y entregarlas.
 */
#[Group('ADM-20/21 Mostrador', description: 'Admin, operador y cajero.', weight: 20)]
class MostradorController extends Controller
{
    public function __construct(
        private AdmitirEnvioAction $admision,
        private EntregarEnVentanillaAction $ventanilla,
    ) {}

    // ---- Catálogo del mostrador -------------------------------------------------------------

    /**
     * Lo que necesita la pantalla del mostrador para armar el formulario, sin pedir permisos de
     * administración: las sucursales donde el usuario puede atender (todas si no tiene ninguna
     * asignada), las de retiro, los servicios activos, las ciudades y los tipos de embalaje.
     */
    public function catalogo(Request $request): JsonResponse
    {
        $suyas = $request->user()->sucursales()->pluck('branches.id');
        $activas = Branch::where('activa', true)->with('ciudad:id,nombre')->orderBy('name')->get();
        $sucursal = fn (Branch $b) => ['id' => $b->id, 'nombre' => $b->name, 'abreviatura' => $b->abreviatura,
            'ciudad_id' => $b->ciudad_id, 'ciudad' => $b->ciudad?->nombre];

        return response()->json(['data' => [
            'sucursales' => $activas->filter(fn (Branch $b) => $suyas->isEmpty() || $suyas->contains($b->id))->map($sucursal)->values(),
            'sucursales_retiro' => $activas->map($sucursal)->values(),
            'servicios' => Servicio::where('activo', true)->orderBy('nombre')->get()->map(fn (Servicio $s) => [
                'id' => $s->id, 'codigo' => $s->codigo, 'nombre' => $s->nombre, 'ambito' => $s->ambito,
                'admite_seguro' => (bool) $s->admite_seguro, 'peso_max_pieza_kg' => $s->peso_max_pieza_kg !== null ? (float) $s->peso_max_pieza_kg : null,
            ]),
            'ciudades' => Ciudad::orderBy('nombre')->get(['id', 'nombre']),
            'tipos_embalaje' => TipoEmbalaje::orderBy('descripcion')->get()->map(fn (TipoEmbalaje $t) => [
                'codigo' => $t->codigo, 'descripcion' => $t->descripcion, 'requiere_dimensiones' => (bool) $t->requiere_dimensiones,
                'peso_maximo_kg' => $t->peso_maximo_kg !== null ? (float) $t->peso_maximo_kg : null,
            ]),
        ]]);
    }

    // ---- Remitente y destinatarios ---------------------------------------------------------

    /** Buscar remitente por CI/NIT o celular. */
    public function buscarClientes(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'documento' => ['required_without:celular', 'nullable', 'string', 'max:20'],
            'celular' => ['required_without:documento', 'nullable', 'string', 'max:20'],
        ]);

        $clientes = Cliente::query()
            ->when($datos['documento'] ?? null, fn ($q, $doc) => $q->where(fn ($w) => $w->where('nro_documento', $doc)->orWhere('nit', Str::upper($doc))))
            ->when($datos['celular'] ?? null, fn ($q, $cel) => $q->where('celular', $cel))
            ->orderBy('nombre')->limit(20)->get();

        return response()->json(['data' => $clientes->map(fn (Cliente $c) => $this->clienteJson($c))]);
    }

    /** Alta en línea con los campos mínimos: queda activa al instante (canal MOSTRADOR). */
    public function altaCliente(Request $request): JsonResponse
    {
        $tipo = $request->input('tipo_persona');
        $datos = $request->validate([
            'tipo_persona' => ['required', Rule::in(['NATURAL', 'CORPORATIVO'])],
            'nombre' => ['required', 'string', 'max:150'],
            'celular' => ['required', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'tipo_documento_codigo' => [Rule::requiredIf($tipo === 'NATURAL'), 'nullable', Rule::exists('tipo_documento', 'codigo')],
            'nro_documento' => [Rule::requiredIf($tipo === 'NATURAL'), 'nullable', 'string', 'max:20',
                Rule::unique('cliente', 'nro_documento')->where('tipo_persona', 'NATURAL')->whereNull('deleted_at')
                    ->where('tipo_documento_codigo', $request->input('tipo_documento_codigo'))->whereNull('complemento_doc')],
            'nit' => [Rule::requiredIf($tipo === 'CORPORATIVO'), 'nullable', 'string', 'max:20',
                Rule::unique('cliente', 'nit')->where('tipo_persona', 'CORPORATIVO')->whereNull('deleted_at')],
            'razon_social' => [Rule::requiredIf($tipo === 'CORPORATIVO'), 'nullable', 'string', 'max:200'],
        ], ['nro_documento.unique' => 'Ya hay un cliente con ese documento: buscalo.', 'nit.unique' => 'Ya hay un cliente con ese NIT: buscalo.']);

        // Lo atiende la sucursal del mostrador donde se dio de alta (su cuenta corriente es de ahí).
        $cliente = Cliente::create($datos + ['canal_alta' => 'MOSTRADOR', 'aprobado_por' => $request->user()->id, 'sucursal_id' => $this->sucursal($request)->id]);
        $cliente->update(['codigo' => $cliente->codigo ?? 'CLI-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT)]);

        return response()->json(['data' => $this->clienteJson($cliente->fresh())], 201);
    }

    /** Saldo a favor del cliente (cuenta corriente) y sus últimos movimientos. */
    public function saldoFavor(Cliente $cliente): JsonResponse
    {
        return response()->json(['data' => SaldoFavor::resumen($cliente->id)]);
    }

    /** Devolver en efectivo el saldo a favor (todo o parte): sale de esta caja. */
    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    public function devolverSaldo(Request $request, Cliente $cliente): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $d = $request->validate(['importe' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'motivo' => ['required', 'string', 'max:150']]);
        $r = app(SaldoFavor::class)->devolver($cliente, (float) $d['importe'], $d['motivo'], $request->user(), $sucursal->id);

        return response()->json(['data' => ['devuelto' => -(float) $r['pago']->importe, 'saldo_a_favor' => SaldoFavor::disponible($cliente->id),
            /** Notas de crédito contra la factura de la guía que generó el saldo (vacío si no hay factura de origen). */
            'notas_credito' => $r['notas']->map(fn ($n) => NotasCredito::json($n->fresh()))->values()]], 201);
    }

    /** Destinatarios frecuentes del cliente, con sus direcciones. */
    public function destinatarios(Cliente $cliente): JsonResponse
    {
        $contactos = Contacto::with(['direcciones' => fn ($q) => $q->with('ciudad:id,nombre')])->where('cliente_id', $cliente->id)
            ->orderBy('nombre')->get();

        return response()->json(['data' => $contactos->map(fn (Contacto $c) => [
            'id' => $c->id, 'nombre' => $c->nombre, 'celular' => $c->celular, 'documento' => $c->nro_documento,
            'direcciones' => $c->direcciones->map(fn ($d) => [
                'id' => $d->id, 'texto' => trim("{$d->calle} {$d->numero}"), 'ciudad_id' => $d->ciudad_id, 'ciudad' => $d->ciudad?->nombre,
            ])->values(),
        ])]);
    }

    // ---- Admisión --------------------------------------------------------------------------

    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal donde se atiende (si el usuario tiene varias o ninguna asignada).')]
    #[BodyParameter('cliente_id', type: 'int', description: 'Remitente (GET /mostrador/clientes o POST /mostrador/clientes).', required: true)]
    #[BodyParameter('servicio_id', type: 'int', description: 'Servicio activo.', required: true)]
    #[BodyParameter('destinatario', type: 'array{nombre: string, celular: string, documento?: string|null, direccion?: string|null, contacto_id?: int|null, direccion_id?: int|null, lat?: float|null, lng?: float|null}', description: 'direccion es obligatoria salvo que retire en sucursal. documento (CI) se usa para entregar asegurados. direccion_id (dirección registrada) o lat/lng ubican la entrega en su zona de reparto (recargo zona extendida).', required: true)]
    #[BodyParameter('retira_en_sucursal_id', type: 'int|null', description: 'Retira en esa sucursal (la guía va ahí).')]
    #[BodyParameter('ciudad_destino_id', type: 'int|null', description: 'Obligatorio si no retira en sucursal.')]
    #[BodyParameter('piezas', type: 'list<array{peso_kg: float, largo_cm?: float|null, ancho_cm?: float|null, alto_cm?: float|null, descripcion?: string|null, tipo_embalaje?: string|null}>', description: 'Los bultos del envío (1 a 99): cada uno lleva su código EMP-GUIA-n/total y su etiqueta. Se cobra por la suma del peso tarifable de cada pieza (el mayor entre real y volumétrico).', required: true)]
    #[BodyParameter('pieza', type: 'array{peso_kg: float, largo_cm?: float|null, ancho_cm?: float|null, alto_cm?: float|null}', description: 'Obsoleto: una sola pieza. Usá piezas.')]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', description: 'PREPAGO: se cobra ahora. COD: flete ahora + monto contra entrega al destinatario. COLLECT: se cobra al entregar. CREDITO: a cuenta corriente.', required: true)]
    #[BodyParameter('monto_cod', type: 'float|null', description: 'Obligatorio para COD.')]
    #[BodyParameter('seguro', type: 'array{categoria: string, valor_asegurado: float, contenido: string, items?: list<array{articulo: string, marca?: string|null, modelo: string, serie_imei: string, estado: string, cantidad?: int, valor_unitario: float}>}|null', description: 'categoria: ELECTRONICO, FRAGIL o GENERAL; items obligatorio para ELECTRONICO.')]
    public function cotizar(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);

        return response()->json(['data' => $this->admision->cotizar($this->validarEnvio($request, $sucursal, conCobro: false), $sucursal)]);
    }

    /** "Cobrar e imprimir": crea la guía (estado REC), cobra y devuelve todo lo que se imprime. */
    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal donde se atiende (si el usuario tiene varias o ninguna asignada).')]
    #[BodyParameter('cliente_id', type: 'int', description: 'Remitente (GET /mostrador/clientes o POST /mostrador/clientes).', required: true)]
    #[BodyParameter('servicio_id', type: 'int', description: 'Servicio activo.', required: true)]
    #[BodyParameter('destinatario', type: 'array{nombre: string, celular: string, documento?: string|null, direccion?: string|null, contacto_id?: int|null, direccion_id?: int|null, lat?: float|null, lng?: float|null}', description: 'direccion es obligatoria salvo que retire en sucursal. documento (CI) se usa para entregar asegurados. direccion_id (dirección registrada) o lat/lng ubican la entrega en su zona de reparto (recargo zona extendida).', required: true)]
    #[BodyParameter('retira_en_sucursal_id', type: 'int|null', description: 'Retira en esa sucursal (la guía va ahí).')]
    #[BodyParameter('ciudad_destino_id', type: 'int|null', description: 'Obligatorio si no retira en sucursal.')]
    #[BodyParameter('piezas', type: 'list<array{peso_kg: float, largo_cm?: float|null, ancho_cm?: float|null, alto_cm?: float|null, descripcion?: string|null, tipo_embalaje?: string|null}>', description: 'Los bultos del envío (1 a 99): cada uno lleva su código EMP-GUIA-n/total y su etiqueta. Se cobra por la suma del peso tarifable de cada pieza (el mayor entre real y volumétrico).', required: true)]
    #[BodyParameter('pieza', type: 'array{peso_kg: float, largo_cm?: float|null, ancho_cm?: float|null, alto_cm?: float|null}', description: 'Obsoleto: una sola pieza. Usá piezas.')]
    #[BodyParameter('modalidad_pago', type: '\'PREPAGO\'|\'COLLECT\'|\'COD\'|\'CREDITO\'', description: 'PREPAGO: se cobra ahora. COD: flete ahora + monto contra entrega al destinatario. COLLECT: se cobra al entregar. CREDITO: a cuenta corriente.', required: true)]
    #[BodyParameter('monto_cod', type: 'float|null', description: 'Obligatorio para COD.')]
    #[BodyParameter('seguro', type: 'array{categoria: string, valor_asegurado: float, contenido: string, items?: list<array{articulo: string, marca?: string|null, modelo: string, serie_imei: string, estado: string, cantidad?: int, valor_unitario: float}>}|null', description: 'categoria: ELECTRONICO, FRAGIL o GENERAL; items obligatorio para ELECTRONICO.')]
    #[BodyParameter('cobro', type: 'array{medio?: string, recibido?: float|null, referencia?: string|null, cupon?: string|null, saldo_favor?: bool}|null', description: 'medio EFECTIVO (recibido >= total, devuelve el cambio) o QR (referencia). Obligatorio para PREPAGO y COD. `cupon` (ADM-24): paga con un cupón; `saldo_favor`: usa el saldo a favor del cliente; lo que no cubren, con el medio.')]
    #[BodyParameter('factura', type: 'array{nit_ci?: string|null, razon_social?: string|null}|null', description: 'Datos de factura; si no vienen, los del cliente.')]
    public function admitir(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $resultado = $this->admision->admitir($this->validarEnvio($request, $sucursal, conCobro: true), $sucursal, $request->user());

        return response()->json(['data' => $this->admisionJson($resultado)], 201);
    }

    /** Lo que se devuelve al admitir: la guía con sus importes, el cobro, el cupón, la etiqueta y la factura. */
    protected function admisionJson(array $resultado): array
    {
        $guia = $resultado['guia'];

        return [
            'guia' => [
                'id' => $guia->id, 'numero' => $guia->numero, 'estado' => $guia->estado, 'modalidad_pago' => $guia->modalidad_pago,
                'total_piezas' => $guia->total_piezas,
                'piezas' => $guia->piezas->sortBy('nro_pieza')->pluck('codigo')->values(),
                'peso_real_kg' => $guia->peso_real_kg !== null ? (float) $guia->peso_real_kg : null,
                'peso_tarifable_kg' => $guia->peso_tarifable_kg !== null ? (float) $guia->peso_tarifable_kg : null,
                'importe_flete' => (float) $guia->importe_flete, 'importe_recargos' => (float) $guia->importe_recargos,
                'importe_seguro' => (float) $guia->importe_seguro, 'importe_total' => (float) $guia->importe_total,
                'monto_cod' => (float) $guia->monto_cod,
                'cargos' => $guia->cargos->map(fn ($c) => ['concepto' => $c->concepto, 'importe' => (float) $c->importe])->values(),
            ],
            'cobro' => $resultado['pago'] ? [
                'medio' => $resultado['pago']->medio, 'importe' => (float) $resultado['pago']->importe, 'cambio' => $resultado['cambio'],
            ] : null,
            /** Lo que pagó el cupón (ADM-24). */
            'cupon' => $resultado['pago_cupon'] ? ['importe' => (float) $resultado['pago_cupon']->importe] : null,
            /** Lo que pagó el saldo a favor del cliente. */
            'saldo_favor' => ($resultado['pago_saldo'] ?? null) ? ['importe' => (float) $resultado['pago_saldo']->importe,
                'queda' => SaldoFavor::disponible((int) $resultado['guia']->cliente_id)] : null,
            'etiqueta_url' => route('tenant.shipments.label', $guia),
            // ADM-13: estado al momento de responder (con el driver simulado y cola sync ya viene EMITIDA).
            'factura' => $resultado['factura'] ? $this->facturaResumen($resultado['factura']->fresh()) : null,
        ];
    }

    /**
     * ADM-24: vender un cupón prepagado (modo "Vendido" con precio de venta). El cobro, en efectivo
     * (con el cambio) o QR, entra a esta caja y la venta se factura.
     */
    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    public function venderCupon(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $d = $request->validate([
            'codigo' => ['required', 'string', 'max:20'],
            'cobro' => ['required', 'array'], 'cobro.medio' => ['required', Rule::in(['EFECTIVO', 'QR'])],
            'cobro.recibido' => ['required_if:cobro.medio,EFECTIVO', 'nullable', 'numeric', 'min:0'],
            'cobro.referencia' => ['required_if:cobro.medio,QR', 'nullable', 'string', 'max:80'],
            'factura' => ['nullable', 'array'], 'factura.nit_ci' => ['nullable', 'string', 'max:20'], 'factura.razon_social' => ['nullable', 'string', 'max:200'],
        ]);
        $cupones = app(Cupones::class);
        $r = $cupones->vender($d['codigo'], $d['cobro'], $d['factura'] ?? null, $request->user(), $sucursal->id);

        return response()->json(['data' => [
            'cupon' => $cupones->json($r['cupon'], true),
            'cobro' => ['medio' => $r['pago']->medio, 'importe' => (float) $r['pago']->importe, 'cambio' => $r['cambio']],
        ]], 201);
    }

    // ---- Caja del día ----------------------------------------------------------------------

    /**
     * Lo que el usuario cobró en mostrador (efectivo y QR) y todavía no rindió en un cierre de caja,
     * sea de hoy o de días anteriores: un cobro no desaparece de la caja porque cambió el día.
     * `pendiente_dias_anteriores` avisa lo que quedó sin cerrar de antes de hoy.
     */
    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    public function caja(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);

        return response()->json(['data' => $this->resumenCaja($request->user()->id, $sucursal)]);
    }

    /** Cierre de caja: declara lo entregado en efectivo; un cajero lo confirma después. */
    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    public function cerrarCaja(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $datos = $request->validate([
            'importe_entregado' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'denominaciones' => ['nullable', 'array'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);

        [$arqueo, $resumen] = DB::transaction(function () use ($request, $sucursal, $datos) {
            // Los cobros que rinde este cierre quedan atados a él (bloqueados: un cobro simultáneo va al próximo).
            $pagos = $this->pagosSinCerrar($request->user()->id, $sucursal)->lockForUpdate()->get(['id', 'medio', 'importe']);
            if ($pagos->isEmpty()) {
                throw ValidationException::withMessages(['caja' => 'No hay cobros desde el último cierre.']);
            }
            $resumen = $this->totales($pagos);

            $arqueo = Arqueo::create([
                'sucursal_id' => $sucursal->id, 'responsable_id' => $request->user()->id, 'realizado_por' => $request->user()->id,
                'importe_esperado' => $resumen['efectivo'], 'importe_entregado' => $datos['importe_entregado'],
                'denominaciones' => $datos['denominaciones'] ?? null, 'observaciones' => $datos['observaciones'] ?? null,
                'estado' => 'DECLARADO', 'declarado_en' => now(), 'realizado_en' => now(),
            ]);
            Pago::whereKey($pagos->modelKeys())->update(['arqueo_id' => $arqueo->id]);

            return [$arqueo, $resumen];
        });

        return response()->json(['data' => [
            'arqueo_id' => $arqueo->id,
            'esperado' => $resumen['efectivo'],
            'entregado' => (float) $datos['importe_entregado'],
            'diferencia' => round((float) $datos['importe_entregado'] - $resumen['efectivo'], 2),
            'qr' => $resumen['qr'],
        ]], 201);
    }

    // ---- Entrega en ventanilla -------------------------------------------------------------

    /** Guías para retirar en esta sucursal; `q` = número de guía, CI o celular del destinatario. */
    #[QueryParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    public function retiros(Request $request): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $datos = $request->validate(['q' => ['nullable', 'string', 'max:30']]);
        $diasCustodia = (int) ParametrosEmpresa::valor('operacion', 'dias_custodia');

        $guias = Guia::with('piezas:id,guia_id,codigo')
            ->where('sucursal_retiro_id', $sucursal->id)
            ->whereNotIn('estado', ['ENT', 'ANU', 'DEV'])
            ->when($datos['q'] ?? null, function ($q, $texto) {
                $q->where(fn ($w) => $w->where('destinatario->telefono', $texto)->orWhere('destinatario->documento', $texto)
                    ->when(ctype_digit($texto), fn ($x) => $x->orWhere('numero', (int) $texto)));
            })
            ->orderBy('created_at')->limit(50)->get();

        $llegadas = EventoTracking::whereIn('guia_id', $guias->pluck('id'))->whereIn('estado', EntregarEnVentanillaAction::ESTADOS_DISPONIBLE)
            ->selectRaw('guia_id, min(ocurrido_en) as llego')->groupBy('guia_id')->pluck('llego', 'guia_id');

        return response()->json([
            'data' => $guias->map(function (Guia $g) use ($llegadas, $diasCustodia) {
                // timestamptz llega en la zona de la sesión de Postgres: se pasa a la de la app antes de contar días.
                // Días entre fechas "de reloj" (la base devuelve la hora tal como la escribió la app).
                $llego = isset($llegadas[$g->id]) ? Carbon::parse(Carbon::parse($llegadas[$g->id])->toDateString()) : null;
                $dias = $llego ? (int) $llego->diffInDays(today()) : null;

                return [
                    'id' => $g->id, 'numero' => $g->numero, 'estado' => $g->estado,
                    'disponible' => in_array($g->estado, EntregarEnVentanillaAction::ESTADOS_DISPONIBLE, true),
                    'destinatario' => $g->destinatario,
                    'asegurado' => (bool) $g->asegurado,
                    'piezas' => $g->piezas->pluck('codigo'),
                    'dias_en_custodia' => $dias,
                    'custodia_vencida' => $dias !== null && $dias > $diasCustodia,
                    'por_cobrar' => $this->ventanilla->pendienteDeCobro($g),
                ];
            }),
            'meta' => ['sucursal' => $sucursal->abreviatura ?? $sucursal->name, 'dias_custodia' => $diasCustodia],
        ]);
    }

    #[BodyParameter('sucursal_id', type: 'int', description: 'Sucursal (si el usuario tiene varias o ninguna).')]
    #[BodyParameter('factura', type: 'array{nit_ci?: string|null, razon_social?: string|null}|null', description: 'Datos de factura del "por cobrar"; si no, los del destinatario.')]
    public function entregar(Request $request, Guia $guia): JsonResponse
    {
        $sucursal = $this->sucursal($request);
        $datos = $request->validate([
            'receptor_nombre' => ['required', 'string', 'max:150'],
            'receptor_doc' => ['required', 'string', 'max:20'],
            'receptor_parentesco' => ['nullable', 'string', 'max:40'],
            'foto_url' => ['nullable', 'string', 'max:500'],
            'firma_url' => ['nullable', 'string', 'max:500'],
            /** Foto de quien retira (multipart): se guarda y reemplaza a foto_url. */
            'foto' => ['nullable', 'image', 'max:6144'],
            /** Firma de quien retira (multipart, PNG del panel): se guarda y reemplaza a firma_url. */
            'firma' => ['nullable', 'image', 'max:2048'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'piezas' => ['required', 'array', 'min:1'],
            'piezas.*' => ['string', 'max:30'],
            'cobro' => ['nullable', 'array'],
            'cobro.medio' => ['nullable', Rule::in(['EFECTIVO', 'QR'])],
            'cobro.recibido' => ['nullable', 'numeric', 'min:0'],
            'cobro.referencia' => ['nullable', 'string', 'max:80'],
            'cobro.cupon' => ['nullable', 'string', 'max:20'],
            'factura' => ['nullable', 'array'],
            'factura.nit_ci' => ['nullable', 'string', 'max:20'],
            'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'enviar_constancia' => ['sometimes', 'boolean'],
        ], [], ['receptor_doc' => 'CI de quien retira', 'piezas' => 'piezas leídas']);

        foreach (['foto' => 'foto_url', 'firma' => 'firma_url'] as $archivo => $campo) {
            if ($request->hasFile($archivo)) {
                $datos[$campo] = $request->file($archivo)->store("entregas/{$guia->id}", 'local');
            }
            unset($datos[$archivo]);
        }
        $r = $this->ventanilla->entregar($guia->load('piezas'), $datos, $sucursal, $request->user());

        return response()->json(['data' => [
            'constancia' => [
                'guia' => $r['guia']->numero,
                'entregado_a' => $datos['receptor_nombre'],
                'documento' => $datos['receptor_doc'],
                'parentesco' => $datos['receptor_parentesco'] ?? null,
                'sucursal' => $sucursal->name,
                'atendido_por' => $request->user()->name,
                'fecha' => $r['intento']->ocurrido_en?->toIso8601String(),
                'piezas' => $r['guia']->piezas()->pluck('codigo'),
            ],
            'cobros' => collect($r['pagos'])->map(fn (Pago $p) => ['concepto' => $p->concepto, 'medio' => $p->medio, 'importe' => (float) $p->importe])->values(),
            'cambio' => $r['cambio'],
            'estado' => $r['guia']->estado,
        ]]);
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    protected function validarEnvio(Request $request, Branch $sucursal, bool $conCobro): array
    {
        // Compatibilidad: `pieza` (una sola, versión anterior del contrato) equivale a `piezas: [pieza]`.
        if (! $request->has('piezas') && is_array($request->input('pieza'))) {
            $request->merge(['piezas' => [$request->input('pieza')]]);
        }
        $datos = $request->validate([
            'cliente_id' => ['required', 'integer', Rule::exists('cliente', 'id')],
            'servicio_id' => ['required', 'integer', Rule::exists('servicio', 'id')->where('activo', true)],
            'destinatario' => ['required', 'array'],
            'destinatario.nombre' => ['required', 'string', 'max:150'],
            'destinatario.celular' => ['required', 'string', 'max:20'],
            'destinatario.documento' => ['nullable', 'string', 'max:20'],
            'destinatario.direccion' => ['nullable', 'string', 'max:255', 'required_without:retira_en_sucursal_id'],
            'destinatario.contacto_id' => ['nullable', 'integer', Rule::exists('contacto', 'id')->where('cliente_id', $request->input('cliente_id'))],
            'destinatario.direccion_id' => ['nullable', 'integer', Rule::exists('direccion', 'id')->whereNull('deleted_at')],
            'destinatario.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:destinatario.lng'],
            'destinatario.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:destinatario.lat'],
            'retira_en_sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('activa', true)],
            'ciudad_destino_id' => ['nullable', 'integer', Rule::exists('ciudad', 'id'), 'required_without:retira_en_sucursal_id'],
            'piezas' => ['required', 'array', 'list', 'min:1', 'max:'.CreateGuiaAction::MAX_PIEZAS],
            'piezas.*' => ['required', 'array'],
            'piezas.*.peso_kg' => ['required', 'numeric', 'gt:0', 'max:99999'],
            ...ReglasTransporte::reglas(),
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.ancho_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.alto_cm' => ['nullable', 'numeric', 'gt:0', 'max:9999'],
            'piezas.*.descripcion' => ['nullable', 'string', 'max:200'],
            'piezas.*.tipo_embalaje' => ['nullable', 'string', Rule::exists('tipo_embalaje', 'codigo')],
            'modalidad_pago' => ['required', Rule::in(['PREPAGO', 'COLLECT', 'COD', 'CREDITO'])],
            'monto_cod' => ['nullable', 'numeric', 'min:0', 'max:99999999', 'required_if:modalidad_pago,COD'],
            'seguro' => ['nullable', 'array'],
            'seguro.categoria' => ['required_with:seguro', 'in:ELECTRONICO,FRAGIL,GENERAL'],
            'seguro.valor_asegurado' => ['required_with:seguro', 'numeric', 'min:0.01'],
            'seguro.contenido' => ['required_with:seguro', 'string'],
            'seguro.items' => ['required_if:seguro.categoria,ELECTRONICO', 'array'],
            'seguro.items.*.articulo' => ['required', 'string'],
            'seguro.items.*.marca' => ['nullable', 'string'],
            'seguro.items.*.modelo' => ['required', 'string'],
            'seguro.items.*.serie_imei' => ['required', 'string'],
            'seguro.items.*.estado' => ['required', 'in:NUEVO,USADO,REACONDICIONADO'],
            'seguro.items.*.cantidad' => ['nullable', 'integer', 'min:1'],
            'seguro.items.*.valor_unitario' => ['required', 'numeric', 'min:0.01'],
            ...($conCobro ? [
                'factura' => ['nullable', 'array'],
                'factura.nit_ci' => ['nullable', 'string', 'max:20'],
                'factura.razon_social' => ['nullable', 'string', 'max:200'],
                'cobro' => ['nullable', 'array'],
                'cobro.medio' => ['nullable', Rule::in(['EFECTIVO', 'QR'])],
                'cobro.recibido' => ['nullable', 'numeric', 'min:0'],
                'cobro.referencia' => ['nullable', 'string', 'max:80'],
                'cobro.cupon' => ['nullable', 'string', 'max:20'],
                'cobro.saldo_favor' => ['sometimes', 'boolean'],
            ] : []),
        ], ['destinatario.direccion.required_without' => 'Indicá la dirección de entrega o la sucursal donde retira.'],
            ['servicio_id' => 'servicio', 'ciudad_destino_id' => 'ciudad de destino']);

        if ($datos['modalidad_pago'] === 'COD' && (float) $datos['monto_cod'] <= 0) {
            throw ValidationException::withMessages(['monto_cod' => 'Indicá el monto a cobrar contra entrega.']);
        }
        if (! $sucursal->ciudad_id) {
            throw ValidationException::withMessages(['sucursal_id' => 'La sucursal no tiene ciudad configurada (StageADMIN → Sucursales).']);
        }
        $this->exigirEmbalajes($datos['piezas']);

        return $datos;
    }

    /** Reglas del tipo de embalaje de cada pieza (catálogo): peso máximo y medidas obligatorias. */
    private function exigirEmbalajes(array $piezas): void
    {
        $tipos = TipoEmbalaje::whereIn('codigo', array_filter(array_column($piezas, 'tipo_embalaje')))->get()->keyBy('codigo');
        $errores = [];
        foreach ($piezas as $i => $p) {
            $tipo = $tipos[$p['tipo_embalaje'] ?? ''] ?? null;
            if (! $tipo) {
                continue;
            }
            if ($tipo->peso_maximo_kg !== null && (float) $p['peso_kg'] > (float) $tipo->peso_maximo_kg) {
                $errores["piezas.{$i}.peso_kg"] = 'Pieza '.($i + 1).": un {$tipo->descripcion} admite hasta {$tipo->peso_maximo_kg} kg.";
            }
            if ($tipo->requiere_dimensiones && (empty($p['largo_cm']) || empty($p['ancho_cm']) || empty($p['alto_cm']))) {
                $errores["piezas.{$i}.largo_cm"] = 'Pieza '.($i + 1).": para {$tipo->descripcion} indicá largo, ancho y alto.";
            }
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }
    }

    /** Sucursal de trabajo del usuario (ver docblock de la clase). */
    protected function sucursal(Request $request): Branch
    {
        $request->validate(['sucursal_id' => ['nullable', 'integer']]);
        $suyas = $request->user()->sucursales()->pluck('branches.id');
        $id = $request->integer('sucursal_id') ?: ($suyas->count() === 1 ? $suyas->first() : null);

        if (! $id) {
            throw ValidationException::withMessages(['sucursal_id' => 'Indicá en qué sucursal estás atendiendo.']);
        }
        if ($suyas->isNotEmpty() && ! $suyas->contains($id)) {
            throw ValidationException::withMessages(['sucursal_id' => 'No estás asignado a esa sucursal.']);
        }
        // Roles por sucursal: atender el mostrador tiene que valer en esta sucursal.
        $this->exigirPermisoEnSucursal($request, 'mostrador.atender', (int) $id);

        return Branch::where('activa', true)->findOrFail($id);
    }

    private function resumenCaja(int $userId, Branch $sucursal): array
    {
        $cierresHoy = Arqueo::where('responsable_id', $userId)->whereNull('jornada_id')->where('sucursal_id', $sucursal->id)
            ->where('realizado_en', '>=', today());
        $ultimoCierre = (clone $cierresHoy)->max('realizado_en');

        $pagos = $this->pagosSinCerrar($userId, $sucursal)->get(['medio', 'importe', 'pagado_en']);
        // Hora "de reloj": el día se compara sin convertir de zona (ver Reporte::fecha).
        $anteriores = $pagos->filter(fn (Pago $p) => $p->pagado_en->format('Y-m-d') < today()->toDateString());
        $primero = $pagos->min(fn (Pago $p) => $p->pagado_en->format('Y-m-d H:i:s'));

        return [
            'desde' => Carbon::parse($ultimoCierre ?? ($anteriores->isNotEmpty() ? $primero : today()))->toIso8601String(),
            ...$this->totales($pagos),
            'cierres_hoy' => $cierresHoy->count(),
            'pendiente_dias_anteriores' => $anteriores->isEmpty() ? null : [
                ...$this->totales($anteriores),
                'desde_fecha' => substr((string) $primero, 0, 10),
                'mensaje' => 'Tenés cobros sin cerrar de días anteriores: se rinden en el próximo cierre de caja.',
            ],
        ];
    }

    /**
     * Cobros de mostrador del operador en esta sucursal (flete al admitir, flete/COD al entregar en
     * ventanilla; en efectivo o QR, lo que entra a la caja) que todavía no rindió en un cierre. Sin
     * límite de fecha: lo que quedó sin cerrar ayer sigue en la caja hasta el próximo cierre.
     */
    private function pagosSinCerrar(int $userId, Branch $sucursal)
    {
        return Pago::where('cobrado_por', $userId)->whereNull('jornada_id')->whereNull('arqueo_id')
            ->where('sucursal_id', $sucursal->id)->where('estado', 'CONFIRMADO')
            ->whereIn('concepto', ['FLETE', 'COD', 'ALMACENAJE', 'VENTA_CUPON', 'DEVOLUCION'])->whereIn('medio', ['EFECTIVO', 'QR']);
    }

    private function totales($pagos): array
    {
        return [
            'efectivo' => round((float) $pagos->where('medio', 'EFECTIVO')->sum('importe'), 2),
            'qr' => round((float) $pagos->where('medio', 'QR')->sum('importe'), 2),
            'cantidad_cobros' => $pagos->count(),
        ];
    }

    private function facturaResumen(Factura $f): array
    {
        return [
            'id' => $f->id, 'estado' => $f->estado, 'nit_ci' => $f->nit_ci, 'razon_social' => $f->razon_social,
            'numero' => $f->erp_numero, 'cuf' => $f->erp_cuf, 'importe' => (float) $f->importe_total,
        ];
    }

    private function clienteJson(Cliente $c): array
    {
        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'tipo_persona' => $c->tipo_persona, 'nombre' => $c->nombre,
            'razon_social' => $c->razon_social, 'documento' => $c->tipo_persona === 'CORPORATIVO' ? $c->nit : $c->nro_documento,
            'celular' => $c->celular, 'estado' => $c->estado, 'modalidad_pago' => $c->modalidad_pago,
            'puede_enviar' => ! in_array($c->estado, ['BLOQUEADO', 'RECHAZADO', 'INACTIVO'], true),
            /** Lo que tiene a favor en su cuenta corriente (se usa como pago o se devuelve en efectivo). */
            'saldo_a_favor' => SaldoFavor::disponible($c->id),
        ];
    }
}
