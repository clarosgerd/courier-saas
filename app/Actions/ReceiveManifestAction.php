<?php

namespace App\Actions;

use App\Models\Manifest;
use Illuminate\Validation\ValidationException;

/**
 * T19 del plan -- el manifiesto llega a la bodega de destino. A proposito NO
 * cambia el status de cada guia (no es lo mismo "llego a la bodega de destino"
 * que "se entrego al destinatario final" -- eso es despacho local, fuera de
 * este alcance, T20/panel de despacho).
 */
class ReceiveManifestAction
{
    public function handle(Manifest $manifest): Manifest
    {
        if ($manifest->status !== 'in_transit') {
            throw ValidationException::withMessages([
                'manifest' => ['Este manifiesto no está en tránsito.'],
            ]);
        }

        $manifest->update(['status' => 'delivered', 'received_at' => now()]);

        return $manifest;
    }
}
