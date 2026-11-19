<?php

namespace App\Http\Controllers;

use App\Actions\CreateShipmentAction;
use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class ShipmentController extends Controller
{
    public function index(): View
    {
        $shipments = Shipment::with('courier')->latest()->get();

        return view('shipments.index', ['shipments' => $shipments]);
    }

    public function apiIndex(): JsonResponse
    {
        $shipments = Shipment::with('courier')->latest()->get([
            'id', 'tracking_number', 'recipient_name', 'origin_city', 'destination_city',
            'status', 'payment_type', 'cod_amount', 'courier_id',
        ]);

        return response()->json(['data' => $shipments]);
    }

    public function apiStore(Request $request, CreateShipmentAction $action): JsonResponse
    {
        $data = $request->validate([
            'sender_name' => ['required', 'string'],
            'sender_phone' => ['required', 'string'],
            'sender_address' => ['required', 'string'],
            'merchant_code' => ['nullable', 'string'],
            'recipient_name' => ['required', 'string'],
            'recipient_phone' => ['required', 'string'],
            'recipient_address' => ['required', 'string'],
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'origin_department' => ['nullable', 'string'],
            'destination_department' => ['nullable', 'string'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'payment_type' => ['nullable', 'in:cod,prepaid'],
            'cod_amount' => ['nullable', 'numeric', 'min:0'],
            'courier_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $shipment = $action->handle($data);

        return response()->json(['data' => $shipment], 201);
    }

    /** Historial de estados de la guia (T18) -- lo que ve el cliente/comercio rastreando su envio. */
    public function apiEvents(Shipment $shipment): JsonResponse
    {
        return response()->json([
            'data' => $shipment->events()->with('causedBy:id,name')->get(['id', 'shipment_id', 'status', 'note', 'caused_by_user_id', 'created_at']),
        ]);
    }

    /**
     * Etiqueta PDF (T21) -- generada en cola (GenerateShipmentLabel) al crear la
     * guia. 202 mientras todavia no esta lista en vez de 404: la guia existe,
     * el PDF solo esta en camino.
     */
    public function label(Shipment $shipment): JsonResponse|Response
    {
        if (! $shipment->label_path || ! Storage::disk('local')->exists($shipment->label_path)) {
            return response()->json(['message' => 'La etiqueta todavía se está generando.'], 202);
        }

        return response(Storage::disk('local')->get($shipment->label_path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$shipment->tracking_number}.pdf\"",
        ]);
    }
}
