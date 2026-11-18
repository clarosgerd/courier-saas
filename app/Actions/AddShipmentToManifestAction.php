<?php

namespace App\Actions;

use App\Models\Manifest;
use App\Models\Shipment;
use Illuminate\Validation\ValidationException;

/**
 * T19 del plan. Solo entran guias interdepartamentales (mismo departamento de
 * origen/destino que el manifiesto) que todavia no estan en otro manifiesto
 * abierto -- y solo mientras el manifiesto sigue 'open' (en bodega).
 */
class AddShipmentToManifestAction
{
    public function handle(Manifest $manifest, Shipment $shipment): Shipment
    {
        if ($manifest->status !== 'open') {
            throw ValidationException::withMessages([
                'manifest' => ['Este manifiesto ya salió de bodega, no se le pueden agregar más guías.'],
            ]);
        }

        if ($shipment->manifest_id !== null && $shipment->manifest_id !== $manifest->id) {
            throw ValidationException::withMessages([
                'shipment' => ['Esta guía ya está en otro manifiesto.'],
            ]);
        }

        if ($shipment->origin_department !== $manifest->origin_department
            || $shipment->destination_department !== $manifest->destination_department) {
            throw ValidationException::withMessages([
                'shipment' => ['La ruta de la guía no coincide con la del manifiesto.'],
            ]);
        }

        $shipment->update(['manifest_id' => $manifest->id]);

        return $shipment;
    }
}
