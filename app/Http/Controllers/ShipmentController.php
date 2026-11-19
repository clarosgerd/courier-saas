<?php

namespace App\Http\Controllers;

use App\Actions\CreateShipmentAction;
use App\Actions\RecordShipmentEventAction;
use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
            'merchant_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'merchant')],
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

    /**
     * T45 del plan -- lo que la app del mensajero manda offline-first al
     * recuperar señal (cambio de estado + POD + GPS), envuelto en
     * Idempotency-Key (middleware 'idempotent' en la ruta) para que un
     * reintento por conectividad no duplique el evento.
     */
    public function recordEvent(Request $request, Shipment $shipment, RecordShipmentEventAction $action): JsonResponse
    {
        $user = Auth::user();
        if ($user->role === 'mensajero' && $shipment->courier_id !== $user->id) {
            throw ValidationException::withMessages([
                'shipment' => ['Esta guía no está asignada a este mensajero.'],
            ]);
        }

        $data = $request->validate([
            'status' => ['required', 'in:pending,picked_up,in_transit,delivered,failed,cancelled'],
            'note' => ['nullable', 'string'],
            'pod_photo_url' => ['nullable', 'string'],
            'signature_url' => ['nullable', 'string'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        return response()->json(['data' => $action->handle($shipment, $data)]);
    }
}
