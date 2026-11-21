<?php

namespace App\Http\Controllers;

use App\Actions\AddGuiaToManifiestoAction;
use App\Actions\CreateManifiestoAction;
use App\Actions\DispatchManifiestoAction;
use App\Actions\ReceiveManifiestoFisicaAction;
use App\Actions\ReceiveManifiestoItemAction;
use App\Actions\ReceiveManifiestoTeoricaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Guia;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cutover completo a `manifiesto`/`despacho`/`manifiesto_item` (fase 6 de
 * STAGE-CARGO, decisión del usuario posterior a completar las 10 fases) --
 * reemplaza a `Manifest`/`manifests` (T19). Contrato de API nuevo a
 * propósito: `sucursal_origen_id`/`sucursal_destino_id` reales en vez de
 * texto libre (`origin_department`/`destination_department`), y recepción
 * en 2 pasos reales (teórica + física) en vez de uno solo.
 */
class ManifestController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Manifiesto::with('sucursalOrigen:id,name', 'sucursalDestino:id,name')->latest('id')->get(),
        ]);
    }

    public function show(Manifiesto $manifiesto): JsonResponse
    {
        $manifiesto->load('sucursalOrigen:id,name', 'sucursalDestino:id,name', 'items.pieza.guia:id,numero,destinatario,estado', 'despachos');

        return response()->json(['data' => $manifiesto, 'guias' => $manifiesto->guias()]);
    }

    public function store(Request $request, CreateManifiestoAction $action): JsonResponse
    {
        $data = $request->validate([
            'sucursal_origen_id' => ['required', 'integer', 'exists:branches,id'],
            'sucursal_destino_id' => ['required', 'integer', 'exists:branches,id'],
        ]);

        return response()->json(['data' => $action->handle($data)], 201);
    }

    public function addShipment(Request $request, Manifiesto $manifiesto, AddGuiaToManifiestoAction $action): JsonResponse
    {
        $data = $request->validate(['guia_id' => ['required', 'uuid', 'exists:guia,id']]);

        $guia = $action->handle($manifiesto, Guia::findOrFail($data['guia_id']));

        return response()->json(['data' => $guia]);
    }

    public function dispatch(Request $request, Manifiesto $manifiesto, DispatchManifiestoAction $action, RecordGuiaEventoAction $evento): JsonResponse
    {
        $data = $request->validate([
            'transportista_id' => ['required', 'integer', 'exists:transportista,id'],
            'vehiculo_id' => ['nullable', 'integer', 'exists:vehiculo,id'],
            'itinerario_id' => ['nullable', 'integer', 'exists:itinerario,id'],
        ]);

        return response()->json(['data' => $action->handle($manifiesto, $data, $evento)]);
    }

    public function receiveTeorica(Manifiesto $manifiesto, ReceiveManifiestoTeoricaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($manifiesto, Auth::id())]);
    }

    /** Escaneo pieza por pieza durante el conteo físico en destino -- `{item}` debe pertenecer al manifiesto de la URL. */
    public function receiveItem(Manifiesto $manifiesto, ManifiestoItem $item, ReceiveManifiestoItemAction $action): JsonResponse
    {
        abort_if($item->manifiesto_id !== $manifiesto->id, 404);

        return response()->json(['data' => $action->handle($item, Auth::id())]);
    }

    public function receiveFisica(Manifiesto $manifiesto, ReceiveManifiestoFisicaAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($manifiesto, Auth::id())]);
    }
}
