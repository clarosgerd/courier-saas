<?php

namespace App\Http\Controllers\StageCli;

use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Casillero;
use App\Support\Box\CotizadorBox;
use App\Support\Box\Embarques;
use App\Support\Box\InteriorBox;
use App\Support\Box\PagoBox;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageCLI · CLI-19 / CLI-21 Los paquetes de mi casillero (StageBOX).
 *
 * Pestañas: En Miami, En camino, Listos para retirar y Entregados (las prealertas pendientes están en
 * `/cli/casillero/prealertas`); cada paquete con tienda, contenido, foto de recepción, peso cobrable,
 * importe en USD y en Bs (venta de hoy) y estado. Detalle (CLI-21): tracking de la tienda, pesos real,
 * volumétrico y cobrable, embarque y modalidad, y el rastreo unificado con los dos tramos (el
 * casillero y, si va a otra ciudad, la courier). "Pagar" con QR (en Bs con el cambio del día; trae
 * su factura), "Enviar a otra ciudad" (solo pagado) y la calculadora de importe.
 */
#[Group('CLI-21 Paquetes del casillero', weight: 21)]
class PaqueteBoxController extends CliController
{
    public const PESTANAS = [
        'EN_MIAMI' => ['EN_MIAMI'],
        'EN_CAMINO' => ['EMBARCADO', 'EN_ADUANA', 'LIBERADO', 'EN_BOLIVIA', 'EN_CAMINO'],
        'LISTO' => ['LISTO', 'EN_REPARTO'],
        'ENTREGADO' => ['ENTREGADO'],
    ];

    public function __construct(private PagoBox $pagos, private InteriorBox $interior) {}

    #[QueryParameter('estado', type: 'string', description: 'Pestaña: EN_MIAMI, EN_CAMINO, LISTO o ENTREGADO (sin esto, todos).')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['estado' => ['nullable', Rule::in(array_keys(self::PESTANAS))]]);
        $c = $this->casillero($request);
        $lista = BoxPaquete::where('casillero_id', $c->id)->when($f['estado'] ?? null, fn ($q, $e) => $q->whereIn('estado', self::PESTANAS[$e]))
            ->whereNotIn('estado', ['SIN_IDENTIFICAR', 'DEVUELTO'])->orderByDesc('recibido_en')->limit(200)->get();

        return response()->json(['data' => $lista->map(fn (BoxPaquete $p) => $this->tarjeta($p))->values()]);
    }

    /** CLI-21: el detalle con el rastreo unificado. */
    public function show(Request $request, int $paquete): JsonResponse
    {
        $p = $this->propio($request, $paquete);
        $e = $p->embarque_id ? BoxEmbarque::find($p->embarque_id) : null;
        $factura = $p->guia_id ? DB::table('factura_guia')->join('factura', 'factura.id', '=', 'factura_guia.factura_id')->where('factura_guia.guia_id', $p->guia_id)
            ->where('factura.estado', '<>', 'ANULADA')->orderByDesc('factura.id')->value('factura.id') : null;

        return response()->json(['data' => $this->tarjeta($p) + [
            'tracking' => $p->tracking, 'peso_real_kg' => (float) $p->peso_kg,
            'peso_volumetrico_kg' => $p->peso_volumetrico_kg !== null ? (float) $p->peso_volumetrico_kg : null,
            'embarque' => $e ? ['codigo' => $e->codigo, 'modalidad' => Embarques::MODALIDADES[$e->modalidad] ?? $e->modalidad] : null,
            /** Para "Descargar factura": `GET /cli/facturas/{factura}/pdf`. */
            'factura_id' => $factura,
            /** Los tramos (casillero y courier del interior), cada uno con su empresa y sus eventos públicos. */
            'rastreo' => $this->interior->rastreoPaquete($p),
        ]]);
    }

    /** Foto de recepción en Miami. */
    public function foto(Request $request, int $paquete): StreamedResponse
    {
        $p = $this->propio($request, $paquete);

        return Storage::disk('local')->response($p->fotos['paquete'] ?? abort(404));
    }

    /** "Pagar": un QR en Bs con la venta de hoy (vence a los 10 minutos). */
    public function pagar(Request $request, int $paquete): JsonResponse
    {
        $qr = $this->pagos->emitirQr($this->propio($request, $paquete), $this->clienteUsuario($request));

        return response()->json(['data' => CobrosQr::json($qr)], 201);
    }

    /** Estado del QR ("Esperando pago…" → "Pago recibido"). */
    public function qr(Request $request, int $paquete): JsonResponse
    {
        $qr = $this->pagos->qr($this->propio($request, $paquete)) ?? abort(404);

        return response()->json(['data' => CobrosQr::json($qr)]);
    }

    /** Las courriers con convenio a las que se puede mandar al interior, con sus ciudades. */
    public function opcionesInterior(): JsonResponse
    {
        return response()->json(['data' => collect($this->interior->convenios())->where('estado', 'APROBADO')
            ->map(fn ($c) => collect($c)->only(['empresa_id', 'empresa', 'ciudades', 'servicio'])->all())->values()]);
    }

    /** "Enviar a otra ciudad": el paquete tiene que estar pagado; el tramo lo cobra la courier al entregar. */
    public function enviarInterior(Request $request, int $paquete): JsonResponse
    {
        $p = $this->propio($request, $paquete);
        $d = $request->validate([
            'empresa_id' => ['required', 'string', 'max:100'], 'ciudad_destino' => ['required', 'string', 'size:3'],
            'direccion' => ['required', 'string', 'max:255'], 'referencia' => ['nullable', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        return response()->json(['data' => $this->interior->solicitarEnvio(['paquete_ids' => [$p->id], 'quien_paga' => 'CLIENTE'] + $d, $request->user())], 201);
    }

    /** Calculadora: peso y medidas → importe estimado en USD y Bs con mi tarifa. */
    public function cotizar(Request $request): JsonResponse
    {
        $d = $request->validate(['peso_kg' => ['required', 'numeric', 'min:0.01', 'max:1000'], 'largo_cm' => ['nullable', 'numeric', 'min:0'],
            'ancho_cm' => ['nullable', 'numeric', 'min:0'], 'alto_cm' => ['nullable', 'numeric', 'min:0']]);
        $c = $this->casillero($request);
        $t = ($c->tarifa_id ? BoxTarifa::find($c->tarifa_id) : null) ?? CotizadorBox::tarifaPorDefecto() ?? abort(404);

        return response()->json(['data' => CotizadorBox::cobrar((float) $d['peso_kg'], $d['largo_cm'] ?? null, $d['ancho_cm'] ?? null, $d['alto_cm'] ?? null, $t)]);
    }

    private function tarjeta(BoxPaquete $p): array
    {
        return [
            'id' => $p->id, 'codigo' => $p->codigo, 'estado' => $p->estado,
            'estado_publico' => $p->guia_id ? DB::table('guia')->join('estado_tracking', 'estado_tracking.codigo', '=', 'guia.estado')->where('guia.id', $p->guia_id)->value('estado_tracking.nombre_publico') : null,
            'tienda' => $p->tienda, 'contenido' => $p->contenido, 'categoria' => $p->categoria, 'tiene_foto' => isset($p->fotos['paquete']),
            'peso_cobrable_kg' => (float) $p->peso_cobrable_kg, 'importe_usd' => (float) $p->importe_usd, 'importe_bs_hoy' => PagoBox::importeBsHoy($p),
            'pagado' => PagoBox::pagado($p),
            'recibido_en' => str_replace(' ', 'T', substr((string) $p->getRawOriginal('recibido_en'), 0, 19)).'Z',
        ];
    }

    private function casillero(Request $request): Casillero
    {
        return Casillero::where('cliente_id', $this->cliente($request)->id)->first()
            ?? abort(response()->json(['message' => 'Todavía no abriste tu casillero.', 'codigo' => 'SIN_CASILLERO'], 404));
    }

    private function propio(Request $request, int $id): BoxPaquete
    {
        return BoxPaquete::where('casillero_id', $this->casillero($request)->id)->whereNotIn('estado', ['SIN_IDENTIFICAR', 'DEVUELTO'])->findOrFail($id);
    }
}
