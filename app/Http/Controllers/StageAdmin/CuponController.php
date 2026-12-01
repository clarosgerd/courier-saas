<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Pagos\Cupones;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageADMIN · ADM-24 Cupones: crear cupones como forma de pago y ver su uso.
 *
 * Tipos: SALDO (Bs que se consumen en varios envíos), ENVIO (N envíos completos) y DESCUENTO
 * (monto fijo o porcentaje). Restricciones opcionales: servicio, peso máximo, monto mínimo, cliente
 * o NIT, usos por cliente y vigencia. Modo de facturación: VENTA (se factura al venderlo), USO (se
 * factura cada envío) o DESCUENTO (rebaja la factura del envío); si no se indica, el sugerido por
 * tipo. Se emiten uno a uno (código automático o escrito) o en lote (NAV26-0001 …) con Excel y vales
 * imprimibles con QR.
 */
#[Group('ADM-24 Cupones', weight: 24)]
class CuponController extends Controller
{
    public function __construct(private Cupones $cupones) {}

    #[QueryParameter('tipo', type: 'string', description: 'SALDO, ENVIO o DESCUENTO.')]
    #[QueryParameter('estado', type: 'string', description: 'ACTIVO, AGOTADO, VENCIDO o ANULADO.')]
    #[QueryParameter('lote', type: 'string')]
    #[QueryParameter('cliente_id', type: 'int')]
    #[QueryParameter('q', type: 'string', description: 'Código.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['tipo' => ['nullable', Rule::in(array_keys(Cupones::TIPOS))], 'estado' => ['nullable', Rule::in(['ACTIVO', 'AGOTADO', 'VENCIDO', 'ANULADO'])],
            'lote' => ['nullable', 'string', 'max:30'], 'cliente_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:20']]);
        $hoy = today()->toDateString();
        $lista = DB::table('cupon')
            ->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->when($f['lote'] ?? null, fn ($q, $l) => $q->where('lote', strtoupper($l)))
            ->when($f['cliente_id'] ?? null, fn ($q, $c) => $q->where('cliente_id', $c))
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where('codigo', 'like', strtoupper($t).'%'))
            ->when($f['estado'] ?? null, fn ($q, $e) => match ($e) {
                'VENCIDO' => $q->where(fn ($w) => $w->where('estado', 'VENCIDO')->orWhere(fn ($x) => $x->where('estado', 'ACTIVO')->where('vigente_hasta', '<', $hoy))),
                'ACTIVO' => $q->where('estado', 'ACTIVO')->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy)),
                default => $q->where('estado', $e),
            })
            ->orderByDesc('id')->limit(500)->get();

        return response()->json(['data' => $lista->map(fn ($c) => $this->cupones->json($c))->values(), 'meta' => $this->cupones->indicadores()]);
    }

    /** "Nuevo cupón": código automático o escrito (mayúsculas, números y guion). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([...$this->reglas(), 'codigo' => ['nullable', 'string', 'regex:/^[A-Za-z0-9-]{4,20}$/']],
            ['codigo.regex' => 'El código lleva de 4 a 20 letras, números o guiones.']);

        return response()->json(['data' => $this->cupones->json($this->cupones->crear($d, $request->user()), true)], 201);
    }

    /** "Emitir lote": cantidad y prefijo (NAV26- → NAV26-0001 … NAV26-0050), mismos parámetros. */
    public function lote(Request $request): JsonResponse
    {
        $d = $request->validate([...$this->reglas(), 'cantidad' => ['required', 'integer', 'min:1', 'max:5000'],
            'prefijo' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{2,14}$/']], ['prefijo.regex' => 'El prefijo lleva de 2 a 14 letras, números o guiones.']);
        $cupones = $this->cupones->emitirLote($d, (int) $d['cantidad'], $d['prefijo'], $request->user());
        $lote = $cupones->first()->lote;

        return response()->json(['data' => ['lote' => $lote, 'cantidad' => $cupones->count(), 'codigos' => $cupones->pluck('codigo'),
            'enlaces' => ['excel' => url("/api/admin/cupones/lotes/{$lote}/excel"), 'vales' => url("/api/admin/cupones/lotes/{$lote}/vales")]]], 201);
    }

    /** Los códigos de un lote en Excel. */
    public function loteExcel(string $lote): BinaryFileResponse
    {
        $cupones = $this->delLote($lote);
        $ruta = Storage::disk('local')->path('exportes/'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $writer = new Writer;
        $writer->openToFile($ruta);
        $writer->addRow(Row::fromValuesWithStyle(['Código', 'Tipo', 'Valor', 'Cliente', 'Vigente desde', 'Vigente hasta', 'Estado', 'Usos', 'Saldo (Bs)', 'Envíos restantes'], new Style(fontBold: true)));
        foreach ($cupones as $c) {
            $j = $this->cupones->json($c);
            $writer->addRow(Row::fromValues([$j['codigo'], Cupones::TIPOS[$j['tipo']], $j['valor_texto'], $j['cliente']->nombre ?? 'Cualquiera', $j['vigente_desde'],
                $j['vigente_hasta'], $j['estado'], $j['usos'], $j['saldo'], $j['envios_restantes']]));
        }
        $writer->close();

        return response()->download($ruta, "cupones-{$lote}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /** Vales imprimibles del lote (PDF carta, tarjeta con código y QR). */
    public function loteVales(string $lote): Response
    {
        $vales = $this->delLote($lote)->map(fn ($c) => [...$this->cupones->json($c),
            'qr' => 'data:image/svg+xml;base64,'.base64_encode((string) QrCode::size(120)->generate($c->codigo))]);
        $pdf = Pdf::loadView('pdf.cupon-vales', ['vales' => $vales, 'lote' => strtoupper($lote), 'empresa' => tenant('name') ?? config('app.name')])->setPaper('letter');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="vales-'.strtoupper($lote).'.pdf"']);
    }

    /** Detalle: saldo, uso por día (gráfico) y tabla de usos. */
    public function show(int $cupon): JsonResponse
    {
        return response()->json(['data' => $this->cupones->json($this->cupones->obtener($cupon), true)]);
    }

    public function anular(Request $request, int $cupon): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->cupones->json($this->cupones->anular($cupon, $d['motivo']), true)]);
    }

    /** "Anular un uso": el pago con cupón queda anulado y el saldo vuelve al cupón. */
    public function anularUso(Request $request, int $uso): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->cupones->json($this->cupones->anularUso($uso, $d['motivo']), true)]);
    }

    /** Factura de la venta de un cupón prepagado (modo VENTA con precio de venta). */
    public function facturarVenta(Request $request, int $cupon): JsonResponse
    {
        $d = $request->validate(['nit_ci' => ['nullable', 'string', 'max:20'], 'razon_social' => ['nullable', 'string', 'max:200']]);

        return response()->json(['data' => $this->cupones->json($this->cupones->facturarVenta($cupon, $d, $request->user()), true)]);
    }

    private function reglas(): array
    {
        return [
            'tipo' => ['required', Rule::in(array_keys(Cupones::TIPOS))],
            /** SALDO: monto en Bs. DESCUENTO: monto fijo (o `porcentaje`). */
            'valor' => ['nullable', 'required_if:tipo,SALDO', 'numeric', 'min:0.01', 'max:999999'],
            'porcentaje' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'envios_incluidos' => ['nullable', 'required_if:tipo,ENVIO', 'integer', 'min:1', 'max:10000'],
            'servicio_id' => ['nullable', 'integer', Rule::exists('servicio', 'id')],
            'peso_max_kg' => ['nullable', 'numeric', 'gt:0'],
            'monto_minimo' => ['nullable', 'numeric', 'min:0'],
            /** Cliente o NIT (opcional): sin ninguno, lo usa cualquiera. */
            'cliente_id' => ['nullable', 'integer', Rule::exists('cliente', 'id')],
            'nit' => ['nullable', 'string', 'max:20'],
            'usos_max_por_cliente' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'vigente_desde' => ['required', 'date_format:Y-m-d'],
            'vigente_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:vigente_desde'],
            /** VENTA (se factura al venderlo), USO (se factura cada envío) o DESCUENTO (rebaja la factura). Default: VENTA para SALDO y ENVIO, DESCUENTO para DESCUENTO. */
            'modo_facturacion' => ['nullable', Rule::in(['VENTA', 'USO', 'DESCUENTO'])],
            'precio_venta' => ['nullable', 'numeric', 'min:0'],
            'descripcion' => ['nullable', 'string', 'max:200'],
            // Un descuento lleva monto o porcentaje, no los dos.
            ...(request()->input('tipo') === 'DESCUENTO' ? ['valor' => ['nullable', 'required_without:porcentaje', 'prohibits:porcentaje', 'numeric', 'min:0.01'],
                'porcentaje' => ['nullable', 'required_without:valor', 'numeric', 'gt:0', 'max:100']] : []),
        ];
    }

    private function delLote(string $lote)
    {
        $cupones = DB::table('cupon')->where('lote', strtoupper($lote))->orderBy('codigo')->get();
        abort_if($cupones->isEmpty(), 404);

        return $cupones;
    }
}
