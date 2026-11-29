<?php

namespace App\Http\Controllers\Air;

use App\Actions\Mostrador\AdmitirEnvioAction;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Guia;
use App\Support\Air\AceptacionAerea;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageAIR · AIR-01 Aceptación en mostrador: recibir carga y emitir la AWB doméstica.
 *
 * Resumen fijo (`POST /air/aceptaciones/cotizar`): piezas, peso real, volumétrico, tarifable e importe.
 * Vuelo sugerido con capacidad libre (`GET /air/vuelos/sugeridos`). "Emitir AWB" (`POST
 * /air/aceptaciones`): AWB "930-12345675", cobro o crédito como en el mostrador, reserva en el vuelo
 * elegido; si no tiene inspección aprobada (ni el expedidor es conocido), queda en la cola de AIR-02.
 * La mercancía peligrosa no se acepta.
 */
#[Group('AIR-01 Aceptación y AWB', weight: 1)]
class AceptacionController extends Controller
{
    public function __construct(private AceptacionAerea $aceptacion, private AdmitirEnvioAction $admision) {}

    /** El resumen de la derecha: peso real, volumétrico, tarifable e importe. */
    public function cotizar(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglas(false));
        $origen = $this->aeropuerto($request, $d['sucursal_id']);
        $c = $this->admision->cotizar(['cliente_id' => $d['cliente_id'] ?? null, 'servicio_id' => $d['servicio_id'], 'modalidad_pago' => $d['modalidad_pago'] ?? 'PREPAGO',
            'retira_en_sucursal_id' => $d['destino_id'], 'piezas' => $d['piezas']], $origen);

        return response()->json(['data' => collect($c)->only(['tiene_tarifa', 'flete', 'importe_recargos', 'total', 'cantidad_piezas', 'peso_real_kg', 'peso_volumetrico_kg', 'peso_tarifable_kg', 'excede_peso'])]);
    }

    #[QueryParameter('origen_id', type: 'int', required: true)]
    #[QueryParameter('destino_id', type: 'int', required: true)]
    #[QueryParameter('peso_kg', type: 'float', description: 'Lo que hay que embarcar (filtra los que no tienen lugar).')]
    public function sugeridos(Request $request): JsonResponse
    {
        $d = $request->validate(['origen_id' => ['required', 'integer'], 'destino_id' => ['required', 'integer'], 'peso_kg' => ['sometimes', 'numeric', 'min:0']]);

        return response()->json(['data' => $this->aceptacion->vuelosSugeridos($d['origen_id'], $d['destino_id'], (float) ($d['peso_kg'] ?? 0))]);
    }

    /** "Emitir AWB". */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglas(true));
        $origen = $this->aeropuerto($request, $d['sucursal_id']);
        $r = $this->aceptacion->emitir($d, $origen, $request->user());

        return response()->json(['data' => $this->awbJson($r['guia']->fresh()) + [
            'reserva' => $r['reserva'] ? ['vuelo_id' => $r['reserva']->vuelo_id, 'estado' => $r['reserva']->estado] : null,
            'cambio' => $r['cambio'],
            /** Sin inspección aprobada: pasa por AIR-02 antes de confirmarse en un vuelo. */
            'requiere_inspeccion' => $r['requiere_inspeccion'],
        ]], 201);
    }

    public function show(string $guia): JsonResponse
    {
        return response()->json(['data' => $this->awbJson($this->awbGuia($guia))]);
    }

    /** AWB imprimible (PDF A4). Las etiquetas de las piezas: `GET /shipments/{guia}/label` (PDF) o ZPL. */
    public function pdf(string $guia): Response
    {
        $g = $this->awbGuia($guia)->load(['piezas', 'cliente', 'sucursalOrigen', 'sucursalDestino', 'ciudadOrigen', 'ciudadDestino', 'servicio']);
        $pdf = Pdf::loadView('pdf.awb', ['g' => $g, 'awb' => AceptacionAerea::awb($g),
            'carga' => DB::table('tipo_carga')->where('codigo', $g->tipo_carga)->value('descripcion'), 'instrucciones' => AceptacionAerea::INSTRUCCIONES])->setPaper('a4');

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="awb-'.AceptacionAerea::awb($g).'.pdf"']);
    }

    private function reglas(bool $emitir): array
    {
        return [
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'destino_id' => ['required', 'integer', 'exists:branches,id'],
            'servicio_id' => ['required', 'integer', Rule::exists('servicio', 'id')->where('ambito', 'AEREO')->where('activo', true)],
            'cliente_id' => [$emitir ? 'required_without:expedidor' : 'nullable', 'nullable', 'integer', 'exists:cliente,id'],
            'piezas' => ['required', 'array', 'min:1', 'max:100'], 'piezas.*.peso_kg' => ['required', 'numeric', 'min:0.01'],
            'piezas.*.largo_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.ancho_cm' => ['nullable', 'numeric', 'min:0'], 'piezas.*.alto_cm' => ['nullable', 'numeric', 'min:0'],
            'modalidad_pago' => [$emitir ? 'required' : 'sometimes', Rule::in(['PREPAGO', 'COLLECT', 'CREDITO'])],
            ...($emitir ? [
                /** Alta rápida si no existe: nombre, documento (CI o NIT) y celular. */
                'expedidor' => ['required_without:cliente_id', 'nullable', 'array'], 'expedidor.nombre' => ['required_with:expedidor', 'string', 'max:150'],
                'expedidor.documento' => ['required_with:expedidor', 'string', 'max:20'], 'expedidor.celular' => ['nullable', 'string', 'max:20'],
                'expedidor.tipo_persona' => ['nullable', Rule::in(['NATURAL', 'CORPORATIVO'])],
                /** Consignatario: recibe el WhatsApp de llegada. */
                'consignatario' => ['required', 'array'], 'consignatario.nombre' => ['required', 'string', 'max:150'],
                'consignatario.documento' => ['required', 'string', 'max:20'], 'consignatario.celular' => ['required', 'string', 'max:20'],
                /** General (CARGA), PEREC, VALOR, AVI (animales vivos), HUM (restos humanos); PELIG no se acepta. */
                'tipo_carga' => ['required', 'string', 'exists:tipo_carga,codigo'],
                'naturaleza' => ['required', 'string', 'max:200'],
                'instrucciones' => ['nullable', 'array'], 'instrucciones.*' => [Rule::in(array_keys(AceptacionAerea::INSTRUCCIONES))],
                'vuelo_id' => ['nullable', 'integer', 'exists:vuelo,id'],
                'cobro' => ['nullable', 'array'], 'cobro.medio' => ['nullable', Rule::in(['EFECTIVO', 'QR'])],
                'cobro.recibido' => ['nullable', 'numeric', 'min:0'], 'cobro.referencia' => ['nullable', 'string', 'max:100'],
                'factura' => ['nullable', 'array'], 'factura.nit_ci' => ['nullable', 'string', 'max:20'], 'factura.razon_social' => ['nullable', 'string', 'max:200'],
            ] : []),
        ];
    }

    private function aeropuerto(Request $request, int $id): Branch
    {
        $b = Branch::findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'aire.aceptar', $b->id);

        return $b;
    }

    private function awbGuia(string $id): Guia
    {
        return Guia::where('tipo', 'AWB')->findOrFail($id);
    }

    private function awbJson(Guia $g): array
    {
        $g->loadMissing(['sucursalOrigen:id,abreviatura,name', 'sucursalDestino:id,abreviatura,name', 'cliente:id,nombre']);

        return [
            'id' => $g->id, 'awb' => AceptacionAerea::awb($g), 'numero' => $g->numero, 'estado' => $g->estado,
            'expedidor' => $g->cliente?->nombre, 'consignatario' => $g->destinatario,
            'origen' => $g->sucursalOrigen?->abreviatura, 'destino' => $g->sucursalDestino?->abreviatura,
            'tipo_carga' => $g->tipo_carga, 'naturaleza' => $g->descripcion, 'instrucciones' => $g->instrucciones_manejo ?? [],
            'piezas' => (int) $g->total_piezas, 'peso_real_kg' => (float) $g->peso_real_kg, 'peso_tarifable_kg' => (float) $g->peso_tarifable_kg,
            'importe_total' => (float) $g->importe_total, 'modalidad_pago' => $g->modalidad_pago,
            /** Inspección aprobada o expedidor conocido: puede confirmarse en un vuelo. */
            'habilitada_para_vuelo' => AceptacionAerea::habilitada($g),
        ];
    }
}
