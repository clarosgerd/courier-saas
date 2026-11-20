<?php

namespace App\Actions;

use App\Models\Manifest;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza el DispatchManifestAction original (T19) -- el manifiesto sale
 * de bodega; cada guía que lleva pasa a DES (despachado), el estado real de
 * estado_tracking para esto (antes era el genérico 'in_transit' de
 * `shipments.status`).
 */
class DispatchManifestAction
{
    public function handle(Manifest $manifest, RecordGuiaEventoAction $evento): Manifest
    {
        if ($manifest->status !== 'open') {
            throw ValidationException::withMessages([
                'manifest' => ['Este manifiesto ya salió de bodega.'],
            ]);
        }

        if ($manifest->guias()->count() === 0) {
            throw ValidationException::withMessages([
                'manifest' => ['Un manifiesto no puede salir de bodega sin guías.'],
            ]);
        }

        $manifest->update(['status' => 'in_transit', 'dispatched_at' => now()]);

        // Una por una (no un UPDATE masivo) para que el trigger de evento_tracking
        // y la notificación de cada guía disparen individualmente (T18/T20).
        $manifest->guias->each(fn ($guia) => $evento->handle($guia, ['estado' => 'DES']));

        return $manifest;
    }
}
