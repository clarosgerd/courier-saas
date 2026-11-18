<?php

namespace App\Actions;

use App\Models\Manifest;
use Illuminate\Validation\ValidationException;

/** T19 del plan -- el manifiesto sale de bodega; cada guia que lleva pasa a 'in_transit'. */
class DispatchManifestAction
{
    public function handle(Manifest $manifest): Manifest
    {
        if ($manifest->status !== 'open') {
            throw ValidationException::withMessages([
                'manifest' => ['Este manifiesto ya salió de bodega.'],
            ]);
        }

        if ($manifest->shipments()->count() === 0) {
            throw ValidationException::withMessages([
                'manifest' => ['Un manifiesto no puede salir de bodega sin guías.'],
            ]);
        }

        $manifest->update(['status' => 'in_transit', 'dispatched_at' => now()]);

        // Una por una (no un UPDATE masivo) para que el hook de Shipment registre
        // el shipment_event y dispare la notificacion de cada guia (T18/T20).
        $manifest->shipments->each(fn ($shipment) => $shipment->update(['status' => 'in_transit']));

        return $manifest;
    }
}
