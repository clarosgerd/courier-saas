<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxPaquete;
use App\Models\Branch;
use App\Support\Box\Casilleros;
use App\Support\Box\RecepcionBox;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * StageBOX · Recepción en Miami.
 *
 * 1. Escanear el tracking de la tienda (`GET /box/recepcion/buscar`): prealerta encontrada (cliente,
 *    tienda, contenido, valor) o, si no hay, el código BOX que trae la etiqueta.
 * 2. Pesar (balanza), medir, elegir categoría y sacar las fotos del paquete y de la etiqueta
 *    (obligatorias). El cotizador (`POST /box/cotizar`) muestra el cobrable y el importe en USD y Bs.
 * 3. "Recibir e imprimir sticker" (`POST /box/recepcion`): el paquete toma su código (UBB-B00000001),
 *    su guía BOX y el cliente recibe el WhatsApp; sin cliente queda en "Sin identificar".
 *    Sticker ZPL: `GET /box/recepcion/{paquete}/sticker`; en PDF, la etiqueta de la guía
 *    (`GET /shipments/{guia}/label`).
 */
#[Group('BOX-01 Recepción en Miami', weight: 1)]
class RecepcionController extends Controller
{
    public function __construct(private RecepcionBox $recepcion) {}

    #[QueryParameter('q', type: 'string', required: true, description: 'Tracking de la tienda o código del casillero (BOX1234).')]
    public function buscar(Request $request): JsonResponse
    {
        $f = $request->validate(['q' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->recepcion->buscar($f['q'])]);
    }

    /** "Recibir e imprimir sticker" (multipart: van las dos fotos). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            /** El warehouse de Miami (sucursal de tipo WAREHOUSE). */
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'tracking' => ['required', 'string', 'min:4', 'max:60'],
            /** Sin esto, se busca la prealerta por el tracking. */
            'prealerta_id' => ['nullable', 'integer'],
            /** Código BOX de la etiqueta, si no hay prealerta. */
            'casillero' => ['nullable', 'string', 'max:12'],
            'etiqueta_nombre' => ['nullable', 'string', 'max:150'],
            'tienda' => ['nullable', 'string', 'max:80'], 'contenido' => ['nullable', 'string', 'max:200'], 'valor_usd' => ['nullable', 'numeric', 'min:0'],
            'categoria' => ['nullable', Rule::in(Casilleros::categorias())],
            'peso_kg' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'largo_cm' => ['nullable', 'numeric', 'min:0'], 'ancho_cm' => ['nullable', 'numeric', 'min:0'], 'alto_cm' => ['nullable', 'numeric', 'min:0'],
            'tarifa_id' => ['nullable', 'integer', 'exists:box_tarifa,id'],
            'foto_paquete' => ['required', 'image', 'max:6144'], 'foto_etiqueta' => ['required', 'image', 'max:6144'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            /** "Enviar a sin identificar" aunque haya prealerta o código (p. ej. casillero suspendido). */
            'sin_identificar' => ['sometimes', 'boolean'],
        ]);
        $warehouse = Branch::findOrFail($d['sucursal_id']);
        $this->exigirPermisoEnSucursal($request, 'box.recibir', $warehouse->id);
        $p = $this->recepcion->recibir($warehouse, $d, $request->file('foto_paquete'), $request->file('foto_etiqueta'), $request->user());

        return response()->json(['data' => RecepcionBox::json($p)], 201);
    }

    public function show(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.recibir', $paquete->sucursal_id);

        return response()->json(['data' => RecepcionBox::json($paquete)]);
    }

    /** Sticker ZPL (impresora térmica 4 × 6"). */
    public function sticker(Request $request, BoxPaquete $paquete): Response
    {
        $this->exigirPermisoEnSucursal($request, 'box.recibir', $paquete->sucursal_id);

        return response(RecepcionBox::zpl($paquete), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
