<?php

namespace App\Actions;

use App\Models\Shipment;
use Illuminate\Support\Facades\Auth;

/**
 * T45 del plan -- un solo punto de entrada para lo que la app del mensajero
 * manda offline-first: cambio de estado, POD (foto/firma) y GPS del momento.
 * Reutiliza el pipeline de Shipment::booted() (shipment_events, notificaciones
 * T20) cuando el estado SI cambia; si no cambia (ej. subir la foto de POD un
 * rato despues de marcar "delivered", con la misma llamada reintentada por
 * conectividad) igual deja un evento propio con los datos nuevos, en vez de
 * perderlos porque "el estado ya era ese".
 */
class RecordShipmentEventAction
{
    /**
     * @param  array{status: string, note?: ?string, pod_photo_url?: ?string, signature_url?: ?string, lat?: ?float, lng?: ?float}  $data
     */
    public function handle(Shipment $shipment, array $data): Shipment
    {
        $extras = array_filter([
            'note' => $data['note'] ?? null,
            'pod_photo_url' => $data['pod_photo_url'] ?? null,
            'signature_url' => $data['signature_url'] ?? null,
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
        ], fn ($v) => $v !== null);

        if ($data['status'] !== $shipment->status) {
            // Shipment::booted() crea el shipment_event al cambiar el status --
            // pendingEventData le pasa los extras para que terminen en ESE evento,
            // sin tener que "adivinar" cual fue despues.
            $shipment->pendingEventData = $extras;
            $shipment->update(['status' => $data['status']]);
        } else {
            $shipment->events()->create([
                'status' => $shipment->status,
                'caused_by_user_id' => Auth::id(),
                ...$extras,
            ]);
        }

        return $shipment->fresh();
    }
}
