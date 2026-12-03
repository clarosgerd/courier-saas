<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Models\BoxEmbarque;
use App\Models\BoxPaquete;
use App\Support\Box\LlegadaBox;
use App\Support\Box\PagoBox;
use App\Support\Pagos\CobrosQr;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * StageBOX · BOX-04 Llegada, cobro y entrega.
 *
 * Llegada: embarques liberados que llegan a la sucursal; "Recibir todo" (teórica) o lectura de cada
 * paquete (física) y cierre con faltantes. Los de esta sucursal quedan listos para retirar (aviso al
 * cliente con el monto); los de otra ciudad, en camino. Entrega: búsqueda por casillero, carnet,
 * tracking o código; detalle con la foto de recepción, peso cobrable e importe en USD y en Bs con el
 * tipo de cambio del día; cobro (efectivo en Bs o USD, QR) y entrega con CI y firma; o a domicilio en
 * la misma ciudad (pasa a reparto).
 */
#[Group('BOX-04 Llegada, cobro y entrega', weight: 4)]
class LlegadaController extends Controller
{
    public function __construct(private LlegadaBox $llegada) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'Sucursal de destino del embarque.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $this->exigirPermisoEnSucursal($request, 'box.entregar', (int) $f['sucursal_id']);

        return response()->json(['data' => $this->llegada->lista((int) $f['sucursal_id'])]);
    }

    public function show(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.entregar', $embarque->sucursal_destino_id);

        return response()->json(['data' => $this->llegada->detalle($embarque)]);
    }

    /** "Recibir todo" (recepción teórica). */
    public function recibirTodo(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.entregar', $embarque->sucursal_destino_id);

        return response()->json(['data' => $this->llegada->recibirTodo($embarque, $request->user())]);
    }

    /** Recepción física: el sticker de un paquete. `resultado` OK o DUPLICADA. */
    public function leer(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.entregar', $embarque->sucursal_destino_id);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->llegada->leer($embarque, $d['codigo'], $request->user())]);
    }

    public function cerrar(Request $request, BoxEmbarque $embarque): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'box.entregar', $embarque->sucursal_destino_id);

        return response()->json(['data' => $this->llegada->cerrar($embarque, $request->user())]);
    }

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('q', type: 'string', description: 'Casillero (BOX1234), carnet, tracking de la tienda o código del paquete. Sin `q`: los listos para retirar.')]
    public function entregas(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'q' => ['nullable', 'string', 'max:60']]);
        $this->exigirPermisoEnSucursal($request, 'box.entregar', (int) $f['sucursal_id']);

        return response()->json(['data' => $this->llegada->buscar((int) $f['sucursal_id'], (string) ($f['q'] ?? ''))]);
    }

    public function entrega(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);

        return response()->json(['data' => $this->llegada->entregaJson($paquete)]);
    }

    /** Foto de recepción (`paquete` o `etiqueta`). */
    public function foto(Request $request, BoxPaquete $paquete, string $tipo): StreamedResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);
        $ruta = $paquete->fotos[$tipo] ?? abort(404);

        return Storage::disk('local')->response($ruta);
    }

    /** Entregar en la oficina (multipart): cobro, CI, foto y firma de quien retira. */
    public function entregar(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);
        $d = $request->validate([
            'receptor_nombre' => ['required', 'string', 'max:150'], 'receptor_doc' => ['required', 'string', 'max:20'],
            'receptor_parentesco' => ['nullable', 'string', 'max:50'],
            'firma' => ['required', 'image', 'max:2048'], 'documento_foto' => ['nullable', 'image', 'max:6144'],
            'cobro' => ['nullable', 'array'], 'cobro.medio' => ['nullable', 'in:EFECTIVO,QR'],
            /** Efectivo en Bs (BOB, por defecto) o en dólares (USD, se convierte con la venta del día). */
            'cobro.moneda' => ['nullable', 'in:BOB,USD'],
            'cobro.recibido' => ['nullable', 'numeric', 'min:0'], 'cobro.referencia' => ['nullable', 'string', 'max:100'],
            /** Cupón (ADM-24) para el flete del paquete; lo que no cubre, con el medio. */
            'cobro.cupon' => ['nullable', 'string', 'max:20'],
            'factura' => ['nullable', 'array'], 'factura.nit_ci' => ['nullable', 'string', 'max:20'], 'factura.razon_social' => ['nullable', 'string', 'max:200'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ]);
        $dir = "box/entregas/{$paquete->id}";
        $d['firma_url'] = $request->file('firma')->store($dir, 'local');
        $d['documento_url'] = $request->file('documento_foto')?->store($dir, 'local');
        unset($d['firma'], $d['documento_foto']);

        return response()->json(['data' => $this->llegada->entregar($paquete, $d, $request->user())], 201);
    }

    /** Entrega a domicilio en la misma ciudad: pasa a reparto (LOG-04); el mensajero cobra al entregar. */
    public function domicilio(Request $request, BoxPaquete $paquete): JsonResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);
        $d = $request->validate(['direccion' => ['required', 'string', 'max:255'], 'referencia' => ['nullable', 'string', 'max:255'],
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'], 'celular' => ['nullable', 'string', 'max:20']]);

        return response()->json(['data' => $this->llegada->aDomicilio($paquete, $d)]);
    }

    /** Un QR para que el cliente pague el paquete (en Bs con la venta de hoy); obligatorio antes de mandarlo al interior. */
    public function qr(Request $request, BoxPaquete $paquete, PagoBox $pagos): JsonResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);

        return response()->json(['data' => CobrosQr::json($pagos->emitirQr($paquete))], 201);
    }

    /** Estado del QR del paquete. */
    public function qrEstado(Request $request, BoxPaquete $paquete, PagoBox $pagos): JsonResponse
    {
        $this->exigirSucursalDelPaquete($request, $paquete);

        return response()->json(['data' => CobrosQr::json($pagos->qr($paquete) ?? abort(404))]);
    }

    private function exigirSucursalDelPaquete(Request $request, BoxPaquete $p): void
    {
        $this->exigirPermisoEnSucursal($request, 'box.entregar', $p->guia_id ? (int) $p->guia()->value('sucursal_destino_id') : null);
    }
}
