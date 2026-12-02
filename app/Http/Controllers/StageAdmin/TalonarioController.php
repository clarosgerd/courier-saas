<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\RangoNumeracion;
use App\Support\Numeracion\Talonarios;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * StageADMIN · ADM-26 Talonarios y agencias.
 *
 * Talonarios: sucursal o agencia, rango (500 a 549), responsable, entregado el, usados (barra) y
 * anulado; "Nuevo talonario" con el siguiente rango libre propuesto (avisa si se superpone),
 * "Imprimir talonario" (PDF de guías en media carta con el número ya impreso) y "Anular". Agencias:
 * comisión (porcentaje o monto por guía, con vigencia) y el reporte mensual. Indicador: registro en
 * origen por sucursal y guías por canal.
 */
#[Group('ADM-26 Talonarios y agencias', weight: 26)]
class TalonarioController extends Controller
{
    public function __construct(private Talonarios $talonarios) {}

    #[QueryParameter('sucursal_id', type: 'int')]
    #[QueryParameter('anulado', type: 'bool')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer'], 'anulado' => ['nullable', 'boolean']]);
        $lista = RangoNumeracion::where('talonario', true)->when($f['sucursal_id'] ?? null, fn ($q, $s) => $q->where('sucursal_id', $s))
            ->when(isset($f['anulado']), fn ($q) => $q->where('activo', ! $request->boolean('anulado')))->orderByDesc('desde')->get();

        return response()->json(['data' => $lista->map(fn ($t) => $this->talonarios->json($t))->values()]);
    }

    /** El siguiente rango libre (para "Nuevo talonario"). */
    #[QueryParameter('cantidad', type: 'int', required: true, example: 50)]
    public function propuesta(Request $request): JsonResponse
    {
        $d = $request->validate(['cantidad' => ['required', 'integer', 'min:1', 'max:500']]);

        return response()->json(['data' => $this->talonarios->propuesta((int) $d['cantidad'])]);
    }

    /** Nuevo talonario: sucursal o agencia, cantidad, responsable (y `desde`, si no se usa el propuesto). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer', Rule::exists('branches', 'id')], 'cantidad' => ['required', 'integer', 'min:1', 'max:500'],
            'desde' => ['nullable', 'integer', 'min:1', 'max:999999999'], 'entregado_a' => ['required', 'string', 'max:120']]);

        return response()->json(['data' => $this->talonarios->json($this->talonarios->crear($d, $request->user()))], 201);
    }

    public function show(int $talonario): JsonResponse
    {
        return response()->json(['data' => $this->talonarios->json($this->talonario($talonario))]);
    }

    /** "Imprimir talonario": PDF de guías en media carta con el número y su QR ya impresos. */
    public function pdf(int $talonario): Response
    {
        $t = $this->talonario($talonario);
        $guias = collect(range($t->desde, $t->hasta))->map(fn ($n) => ['numero' => $n, 'digito' => $n % 7,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::size(110)->generate((string) $n))]);
        $t->update(['impreso_en' => now()]);
        $pdf = Pdf::loadView('pdf.talonario', ['guias' => $guias, 'desde' => $t->desde, 'hasta' => $t->hasta, 'sucursal' => $t->sucursal?->abreviatura ?? '',
            'empresa' => tenant('name') ?? config('app.name')])->setPaper([0, 0, 396, 612]);

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"talonario-{$t->desde}-{$t->hasta}.pdf\""]);
    }

    public function anular(Request $request, int $talonario): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return response()->json(['data' => $this->talonarios->json($this->talonarios->anular($this->talonario($talonario), $d['motivo']))]);
    }

    /** Indicador del mes: registro en origen por sucursal y guías por canal. */
    #[QueryParameter('mes', type: 'string', example: '2026-12')]
    public function indicador(Request $request): JsonResponse
    {
        $d = $request->validate(['mes' => ['nullable', 'date_format:Y-m']]);

        return response()->json(['data' => $this->talonarios->indicador($d['mes'] ?? now()->format('Y-m'))]);
    }

    /** Agencias con su comisión vigente y el historial. */
    public function agencias(): JsonResponse
    {
        return response()->json(['data' => $this->talonarios->agencias()]);
    }

    /** Nueva comisión de una agencia (cierra la vigente el día anterior). */
    public function comision(Request $request, int $sucursal): JsonResponse
    {
        $d = $request->validate(['porcentaje' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_without:monto_por_guia'],
            'monto_por_guia' => ['nullable', 'numeric', 'min:0', 'max:99999'], 'vigente_desde' => ['required', 'date_format:Y-m-d'],
            'vigente_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:vigente_desde']]);
        $this->talonarios->nuevaComision($sucursal, $d, $request->user());

        return response()->json(['data' => $this->talonarios->agencias()->firstWhere('id', $sucursal)], 201);
    }

    /** Reporte mensual: guías registradas en origen, ventas y comisión por agencia. */
    #[QueryParameter('mes', type: 'string', example: '2026-12')]
    public function reporte(Request $request): JsonResponse
    {
        $d = $request->validate(['mes' => ['nullable', 'date_format:Y-m']]);

        return response()->json(['data' => $this->talonarios->reporte($d['mes'] ?? now()->format('Y-m'))]);
    }

    private function talonario(int $id): RangoNumeracion
    {
        return RangoNumeracion::where('talonario', true)->findOrFail($id);
    }
}
