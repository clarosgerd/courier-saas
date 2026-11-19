<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use App\Support\Rates\RateResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * T52 del plan: endpoints publicos (sin login) para que la landing/WebAPP
 * cotice y rastree sin necesitar una cuenta -- "contacto" queda afuera de esta
 * tanda, no hay todavia un destino definido para ese mensaje (email a quien,
 * se guarda en algun lado) para no inventar ese flujo sin que lo pida alguien.
 */
class PublicController extends Controller
{
    /** Cotiza con el motor de tarifas real (T17) sin crear ningun envio. */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'origin_department' => ['nullable', 'string'],
            'destination_department' => ['nullable', 'string'],
            'merchant_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'merchant')],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
        ]);

        // Instancia sin guardar -- el motor de tarifas solo lee atributos, no
        // hace falta (ni corresponde) persistir nada para cotizar.
        $shipmentSinGuardar = new Shipment($data);
        $precio = (new RateResolver)->resolve($shipmentSinGuardar);

        return response()->json([
            'data' => [
                'origin_city' => $data['origin_city'],
                'destination_city' => $data['destination_city'],
                'price' => $precio,
                'tiene_tarifa_configurada' => $precio !== null,
            ],
        ]);
    }

    /** Rastreo público por tracking_number -- solo lo que un cliente necesita ver, nada interno. */
    public function tracking(string $trackingNumber): JsonResponse
    {
        $shipment = Shipment::where('tracking_number', $trackingNumber)->first();

        if (! $shipment) {
            return response()->json(['message' => 'No se encontró ninguna guía con ese código.'], 404);
        }

        return response()->json([
            'data' => [
                'tracking_number' => $shipment->tracking_number,
                'status' => $shipment->status,
                'origin_city' => $shipment->origin_city,
                'destination_city' => $shipment->destination_city,
                // Sin telefonos/direcciones completas ni quien causo cada evento
                // (staff interno) -- esto es publico, sin login.
                'recipient_name' => $shipment->recipient_name,
                'events' => $shipment->events()->get(['status', 'created_at'])->map(fn ($e) => [
                    'status' => $e->status,
                    'created_at' => $e->created_at,
                ]),
            ],
        ]);
    }
}
