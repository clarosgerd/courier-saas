<?php

namespace App\Actions;

use App\Models\Manifiesto;

/**
 * Reemplaza CreateManifestAction (T19) -- cutover a `manifiesto` (fase 6).
 * Arranca vacío ('ABIERTO', en bodega) -- las guías se agregan con
 * AddGuiaToManifiestoAction. `numero` se auto-reserva (`Manifiesto::booted()`).
 */
class CreateManifiestoAction
{
    /** @param  array{sucursal_origen_id: int, sucursal_destino_id: int}  $data */
    public function handle(array $data): Manifiesto
    {
        return Manifiesto::create($data);
    }
}
