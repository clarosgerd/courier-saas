<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\Liquidaciones\LiquidacionCodAction;
use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\LiquidacionCod;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-14 Liquidaciones COD (admin, cajero): lista, pendientes por cliente, generar
 * (uno o en lote), descartar borrador, aprobar y marcar pagada con comprobante.
 * La comisión se configura en ADM-02 (`PATCH /admin/empresa` → `cod.comision_pct`, `cod.comision_minima`).
 */
#[Group('ADM-14 Liquidaciones COD', weight: 14)]
class LiquidacionCodController extends Controller
{
    public function __construct(private LiquidacionCodAction $liquidaciones) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'estado' => ['sometimes', Rule::in(['BORRADOR', 'APROBADA', 'PAGADA'])],
            'cliente_id' => ['sometimes', 'integer'],
            'sucursal_id' => ['sometimes', 'integer'],
        ]);
        // Liquidaciones por sucursal: la del comercio (cliente.sucursal_id). Con un rol limitado, solo las de sus sucursales.
        $permitidas = $this->sucursalesPermitidas($request, 'liquidacion.gestionar');

        $pagina = LiquidacionCod::with('cliente:id,codigo,nombre,sucursal_id', 'cliente.sucursal:id,abreviatura')->withCount('guias')
            ->when($permitidas !== null, fn ($q) => $q->whereHas('cliente', fn ($c) => $c->whereIn('sucursal_id', $permitidas)))
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->whereHas('cliente', fn ($c) => $c->where('sucursal_id', $id)))
            ->when($filtros['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($filtros['cliente_id'] ?? null, fn ($q, $id) => $q->where('cliente_id', $id))
            ->latest('id')->paginate(50);

        return response()->json([
            'data' => collect($pagina->items())->map(fn (LiquidacionCod $l) => $this->resumen($l)),
            'meta' => ['current_page' => $pagina->currentPage(), 'last_page' => $pagina->lastPage(), 'total' => $pagina->total()],
        ]);
    }

    /** Lo pendiente de liquidar por cliente (guías COD entregadas y cobradas, sin liquidación). */
    public function pendientes(Request $request): JsonResponse
    {
        $datos = $request->validate(['hasta' => ['sometimes', 'date'], 'sucursal_id' => ['sometimes', 'integer']]);
        $permitidas = $this->sucursalesPermitidas($request, 'liquidacion.gestionar');
        $pendientes = $this->liquidaciones->pendientes(isset($datos['hasta']) ? Carbon::parse($datos['hasta']) : null);
        $clientes = Cliente::with('sucursal:id,abreviatura')->whereIn('id', $pendientes->pluck('cliente_id'))
            ->when($permitidas !== null, fn ($q) => $q->whereIn('sucursal_id', $permitidas))
            ->when($datos['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->get(['id', 'codigo', 'nombre', 'sucursal_id'])->keyBy('id');

        return response()->json(['data' => $pendientes->filter(fn ($p) => isset($clientes[$p['cliente_id']]))->map(fn ($p) => [
            ...$p,
            'cliente' => ['id' => $p['cliente_id'], 'codigo' => $clientes[$p['cliente_id']]->codigo, 'nombre' => $clientes[$p['cliente_id']]->nombre],
            'sucursal' => $clientes[$p['cliente_id']]->sucursal ? ['id' => $clientes[$p['cliente_id']]->sucursal->id, 'abreviatura' => $clientes[$p['cliente_id']]->sucursal->abreviatura] : null,
        ])->sortBy('cliente.nombre')->values()]);
    }

    /** Generar la liquidación de un cliente para un período (queda en BORRADOR). */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'cliente_id' => ['required', 'integer', Rule::exists('cliente', 'id')],
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
        ]);

        $cliente = Cliente::findOrFail($datos['cliente_id']);
        $this->exigirPermisoSobreRegistro($request, 'liquidacion.gestionar', $cliente->sucursal_id);
        $liquidacion = $this->liquidaciones->generar($cliente, Carbon::parse($datos['desde']), Carbon::parse($datos['hasta']), $request->user());

        return response()->json(['data' => $this->detalle($liquidacion)], 201);
    }

    /** Generar en lote: una liquidación por cada cliente con cobros pendientes en el período. */
    public function lote(Request $request): JsonResponse
    {
        $datos = $request->validate(['desde' => ['required', 'date'], 'hasta' => ['required', 'date', 'after_or_equal:desde']]);
        // Con un rol limitado, el lote solo genera las de comercios de sus sucursales.
        $generadas = $this->liquidaciones->generarLote(Carbon::parse($datos['desde']), Carbon::parse($datos['hasta']), $request->user(),
            $this->sucursalesPermitidas($request, 'liquidacion.gestionar'));

        return response()->json(['data' => $generadas->map(fn (LiquidacionCod $l) => $this->resumen($l->load(['cliente:id,codigo,nombre,sucursal_id', 'cliente.sucursal:id,abreviatura'])->loadCount('guias')))->values()], 201);
    }

    public function show(Request $request, LiquidacionCod $liquidacion): JsonResponse
    {
        $this->exigirSobreLiquidacion($request, $liquidacion);

        return response()->json(['data' => $this->detalle($liquidacion)]);
    }

    /** Descartar un borrador: sus guías vuelven a quedar pendientes. */
    public function destroy(Request $request, LiquidacionCod $liquidacion): JsonResponse
    {
        $this->exigirSobreLiquidacion($request, $liquidacion);
        $this->liquidaciones->descartar($liquidacion);

        return response()->json(['message' => 'Borrador descartado.']);
    }

    public function aprobar(Request $request, LiquidacionCod $liquidacion): JsonResponse
    {
        $this->exigirSobreLiquidacion($request, $liquidacion);

        return response()->json(['data' => $this->detalle($this->liquidaciones->aprobar($liquidacion, $request->user()))]);
    }

    /** "Marcar pagada" con el comprobante del pago al remitente. */
    public function pagar(Request $request, LiquidacionCod $liquidacion): JsonResponse
    {
        $this->exigirSobreLiquidacion($request, $liquidacion);
        $datos = $request->validate([
            'medio' => ['required', Rule::in(['TRANSFERENCIA', 'EFECTIVO', 'QR', 'CHEQUE'])],
            'comprobante' => ['required', 'string', 'max:100'],
            'comprobante_url' => ['nullable', 'url', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], [], ['comprobante' => 'número de comprobante']);

        return response()->json(['data' => $this->detalle($this->liquidaciones->pagar($liquidacion, $datos, $request->user()))]);
    }

    /** @return array{id: int, cliente: array{id: int, codigo: string|null, nombre: string}|null, desde: string, hasta: string, guias: int, total_cobrado: float, comision: float, neto: float, estado: string, created_at: string|null} */
    private function resumen(LiquidacionCod $l): array
    {
        return [
            'id' => $l->id,
            'cliente' => $l->cliente ? ['id' => $l->cliente->id, 'codigo' => $l->cliente->codigo, 'nombre' => $l->cliente->nombre] : null,
            // La del comercio (cliente.sucursal_id); null = de toda la empresa.
            'sucursal' => $l->cliente?->sucursal ? ['id' => $l->cliente->sucursal->id, 'abreviatura' => $l->cliente->sucursal->abreviatura] : null,
            'desde' => $l->desde->toDateString(),
            'hasta' => $l->hasta->toDateString(),
            'guias' => (int) ($l->guias_count ?? $l->guias()->count()),
            'total_cobrado' => (float) $l->total_cobrado,
            'comision' => (float) $l->comision,
            'neto' => (float) $l->neto,
            'estado' => $l->estado,
            'created_at' => $l->created_at?->toIso8601String(),
        ];
    }

    private function detalle(LiquidacionCod $l): array
    {
        $l->load(['cliente:id,codigo,nombre', 'guias:id,numero,destinatario,entregada_en', 'creadaPor:id,name', 'aprobadaPor:id,name', 'pagadaPor:id,name']);

        return [
            ...$this->resumen($l->loadCount('guias')),
            'detalle_guias' => $l->guias->map(fn ($g) => [
                'id' => $g->id, 'numero' => $g->numero, 'destinatario' => $g->destinatario['nombre'] ?? null,
                'entregada_en' => $g->entregada_en?->toIso8601String(),
                'importe_cod' => (float) $g->pivot->importe_cod, 'comision' => (float) $g->pivot->comision,
            ])->values(),
            'generada_por' => $l->creadaPor?->name,
            'aprobada_por' => $l->aprobadaPor?->name,
            'aprobada_en' => $l->aprobada_en?->toIso8601String(),
            'pagada_por' => $l->pagadaPor?->name,
            'pagada_en' => $l->pagada_en?->toIso8601String(),
            'medio_pago' => $l->medio_pago,
            'comprobante' => $l->comprobante,
            'comprobante_url' => $l->comprobante_url,
            'observaciones' => $l->observaciones,
        ];
    }

    /** La liquidación es de la sucursal de su comercio (sin sucursal = de toda la empresa). */
    private function exigirSobreLiquidacion(Request $request, LiquidacionCod $liquidacion): void
    {
        $this->exigirPermisoSobreRegistro($request, 'liquidacion.gestionar', $liquidacion->cliente()->value('sucursal_id'));
    }
}
