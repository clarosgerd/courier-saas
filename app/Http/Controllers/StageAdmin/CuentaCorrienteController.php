<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\CuentasCorrientes\CuentaCorrienteAction;
use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\LiquidacionCod;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-12 Cuentas corrientes y cortes (admin, cajero): clientes con cuenta, detalle
 * con saldo acumulado, abonos, ajustes, compensar liquidaciones COD y corte mensual con factura
 * agrupada (ver `CuentaCorrienteAction`).
 */
#[Group('ADM-12 Cuentas corrientes y cortes', weight: 12)]
class CuentaCorrienteController extends Controller
{
    public function __construct(private CuentaCorrienteAction $cuentas) {}

    /** Clientes con crédito o con movimientos: saldo, vencido, días de mora, último pago. */
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'con_deuda' => ['sometimes', 'boolean'],
            'vencidos' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'string', 'max:100'],
            'sucursal_id' => ['sometimes', 'integer'],
        ]);
        // Roles por sucursal: con el permiso limitado, solo las cuentas de clientes de sus sucursales.
        $permitidas = $this->sucursalesPermitidas($request, 'cuenta_corriente.gestionar');

        $clientes = Cliente::query()->with('sucursal:id,abreviatura')
            ->where(fn ($q) => $q->where('modalidad_pago', 'CREDITO')->orWhereHas('movimientos'))
            ->when($permitidas !== null, fn ($q) => $q->whereIn('sucursal_id', $permitidas))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->when($filtros['q'] ?? null, fn ($q, $t) => $q->where(fn ($w) => $w->where('nombre', 'ilike', "%{$t}%")
                ->orWhere('razon_social', 'ilike', "%{$t}%")->orWhere('codigo', 'ilike', "%{$t}%")->orWhere('nit', 'ilike', "%{$t}%")))
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'modalidad_pago', 'limite_credito', 'dias_credito', 'estado', 'sucursal_id']);

        $filas = $clientes->map(function (Cliente $c) {
            $estado = $this->cuentas->estado($c);

            return [
                'cliente' => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'estado' => $c->estado],
                'sucursal' => $c->sucursal ? ['id' => $c->sucursal->id, 'abreviatura' => $c->sucursal->abreviatura] : null,
                'modalidad_pago' => $c->modalidad_pago,
                'limite_credito' => (float) $c->limite_credito,
                'dias_credito' => $c->dias_credito,
                ...$estado,
                'disponible' => $c->modalidad_pago === 'CREDITO' ? round(max(0, (float) $c->limite_credito - $estado['saldo']), 2) : null,
            ];
        })
            ->when($request->boolean('con_deuda'), fn ($f) => $f->filter(fn ($x) => $x['saldo'] > 0))
            ->when($request->boolean('vencidos'), fn ($f) => $f->filter(fn ($x) => $x['vencido'] > 0))
            ->values();

        return response()->json([
            'data' => $filas,
            'meta' => [
                'total_saldo' => round($filas->sum('saldo'), 2),
                'total_vencido' => round($filas->sum('vencido'), 2),
                'clientes_en_mora' => $filas->where('dias_mora', '>', 0)->count(),
            ],
        ]);
    }

    /** Movimientos con saldo acumulado; con `desde`, arranca del saldo anterior a esa fecha. */
    public function show(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', $cliente->sucursal_id);
        $datos = $request->validate(['desde' => ['sometimes', 'date'], 'hasta' => ['sometimes', 'date']]);
        $desde = isset($datos['desde']) ? Carbon::parse($datos['desde'])->startOfDay() : null;
        $hasta = isset($datos['hasta']) ? Carbon::parse($datos['hasta'])->addDay()->startOfDay() : null;

        $saldoInicial = $desde ? round((float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->where('fecha', '<', $desde)->sum('importe'), 2) : 0.0;
        $movs = CuentaCorrienteMov::with(['guia:id,numero', 'factura:id,erp_numero,estado'])
            ->where('cliente_id', $cliente->id)
            ->when($desde, fn ($q) => $q->where('fecha', '>=', $desde))
            ->when($hasta, fn ($q) => $q->where('fecha', '<', $hasta))
            ->orderBy('fecha')->orderBy('id')->get();

        $acumulado = $saldoInicial;
        $filas = $movs->map(function (CuentaCorrienteMov $m) use (&$acumulado) {
            $acumulado = round($acumulado + (float) $m->importe, 2);

            return [
                'id' => $m->id, 'fecha' => $m->fecha?->toIso8601String(), 'tipo' => $m->tipo, 'descripcion' => $m->descripcion,
                'guia' => $m->guia?->numero, 'factura' => $m->factura ? ['id' => $m->factura->id, 'numero' => $m->factura->erp_numero, 'estado' => $m->factura->estado] : null,
                'cargo' => $m->importe > 0 ? (float) $m->importe : null, 'abono' => $m->importe < 0 ? (float) -$m->importe : null,
                'vence_en' => $m->vence_en?->toDateString(), 'saldo' => $acumulado,
            ];
        });

        return response()->json(['data' => [
            'cliente' => ['id' => $cliente->id, 'codigo' => $cliente->codigo, 'nombre' => $cliente->nombre, 'modalidad_pago' => $cliente->modalidad_pago,
                'limite_credito' => (float) $cliente->limite_credito, 'dias_credito' => $cliente->dias_credito],
            ...$this->cuentas->estado($cliente),
            'saldo_inicial' => $saldoInicial,
            'movimientos' => $filas->values(),
        ]]);
    }

    /** Registrar un pago del cliente a su cuenta. */
    public function abonar(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', $cliente->sucursal_id);
        $datos = $request->validate([
            'importe' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'medio' => ['required', Rule::in(['EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA'])],
            'referencia' => ['nullable', 'string', 'max:80', Rule::unique('pago', 'referencia_externa')->where('medio', $request->input('medio'))],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'descripcion' => ['nullable', 'string', 'max:200'],
        ], ['referencia.unique' => 'Ya hay un pago registrado con esa referencia.']);

        $this->cuentas->abonar($cliente, $datos, $request->user());

        return response()->json(['data' => $this->cuentas->estado($cliente)], 201);
    }

    /** Ajuste manual (positivo = más deuda, negativo = descuento), siempre con motivo. */
    public function ajustar(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', $cliente->sucursal_id);
        $datos = $request->validate([
            'importe' => ['required', 'numeric', 'not_in:0', 'between:-99999999,99999999'],
            'descripcion' => ['required', 'string', 'max:200'],
        ], ['importe.not_in' => 'El ajuste no puede ser cero.']);

        $this->cuentas->ajustar($cliente, (float) $datos['importe'], $datos['descripcion'], $request->user());

        return response()->json(['data' => $this->cuentas->estado($cliente)], 201);
    }

    /** Aplicar una liquidación COD aprobada del cliente contra su deuda (queda PAGADA por compensación). */
    public function compensar(Request $request, Cliente $cliente): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', $cliente->sucursal_id);
        $datos = $request->validate(['liquidacion_id' => ['required', 'integer', Rule::exists('liquidacion_cod', 'id')]]);
        $this->cuentas->compensar($cliente, LiquidacionCod::findOrFail($datos['liquidacion_id']), $request->user());

        return response()->json(['data' => $this->cuentas->estado($cliente)], 201);
    }

    // ---- Corte mensual ---------------------------------------------------------------------

    /** Previsualizar: guías a crédito del período sin facturar, por cliente. */
    public function previsualizarCorte(Request $request): JsonResponse
    {
        // El corte mensual es de toda la empresa: solo con el permiso en todas las sucursales.
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', null);
        $datos = $request->validate(['periodo' => ['required', 'date_format:Y-m']]);

        return response()->json(['data' => $this->cuentas->previsualizar($datos['periodo'])->map(fn ($cargos) => [
            'cliente' => ['id' => $cargos->first()->cliente->id, 'codigo' => $cargos->first()->cliente->codigo, 'nombre' => $cargos->first()->cliente->nombre],
            'guias' => $cargos->map(fn ($c) => ['numero' => $c->guia?->numero, 'fecha' => $c->fecha?->toIso8601String(), 'importe' => (float) $c->importe])->values(),
            'total' => round((float) $cargos->sum('importe'), 2),
        ])->values()]);
    }

    /** "Generar cortes y facturas": una factura agrupada por cliente, enviada a ERPbo en cola. */
    public function generarCortes(Request $request): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', null);
        $datos = $request->validate(['periodo' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')]],
            ['periodo.before_or_equal' => 'No se puede cortar un período futuro.']);
        $facturas = $this->cuentas->generarCortes($datos['periodo'], $request->user());

        return response()->json(['data' => $this->cortesJson($facturas->map->fresh())], 201);
    }

    /** Estado por cliente de los cortes de un período (estado de su factura en ERPbo). */
    public function cortes(Request $request): JsonResponse
    {
        $this->exigirPermisoSobreRegistro($request, 'cuenta_corriente.gestionar', null);
        $datos = $request->validate(['periodo' => ['required', 'date_format:Y-m']]);
        $facturas = Factura::where('tipo', 'AGRUPADA')->whereDate('periodo', "{$datos['periodo']}-01")->orderBy('id')->get();

        return response()->json(['data' => $this->cortesJson($facturas)]);
    }

    private function cortesJson($facturas): array
    {
        $facturas->each->loadMissing(['cliente:id,codigo,nombre'])->each->loadCount('guias');

        return $facturas->map(fn (Factura $f) => [
            'factura_id' => $f->id,
            'cliente' => $f->cliente ? ['id' => $f->cliente->id, 'codigo' => $f->cliente->codigo, 'nombre' => $f->cliente->nombre] : null,
            'guias' => $f->guias_count, 'importe' => (float) $f->importe_total,
            'estado' => $f->estado, 'numero' => $f->erp_numero, 'ultimo_error' => $f->ultimo_error,
        ])->values()->all();
    }
}
