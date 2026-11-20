<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\Manifest;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza AddShipmentToManifestAction (T19). Solo entran guías
 * interdepartamentales (mismo departamento de origen/destino que el
 * manifiesto) que todavía no están en otro manifiesto abierto -- y solo
 * mientras el manifiesto sigue 'open' (en bodega). El departamento ya no es
 * texto libre en la guía: se lee de `ciudad.departamento`.
 */
class AddGuiaToManifestAction
{
    public function handle(Manifest $manifest, Guia $guia): Guia
    {
        if ($manifest->status !== 'open') {
            throw ValidationException::withMessages([
                'manifest' => ['Este manifiesto ya salió de bodega, no se le pueden agregar más guías.'],
            ]);
        }

        if ($guia->manifest_id !== null && $guia->manifest_id !== $manifest->id) {
            throw ValidationException::withMessages([
                'guia' => ['Esta guía ya está en otro manifiesto.'],
            ]);
        }

        $guia->loadMissing('ciudadOrigen', 'ciudadDestino');

        if ($guia->ciudadOrigen->departamento !== $manifest->origin_department
            || $guia->ciudadDestino->departamento !== $manifest->destination_department) {
            throw ValidationException::withMessages([
                'guia' => ['La ruta de la guía no coincide con la del manifiesto.'],
            ]);
        }

        $guia->update(['manifest_id' => $manifest->id]);

        return $guia;
    }
}
