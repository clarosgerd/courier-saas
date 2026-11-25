<?php

namespace App\Actions;

use App\Models\Guia;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza AddGuiaToManifestAction (T19/fase 2b) -- cutover a `manifiesto`
 * (fase 6). La guía no entra directo (`manifiesto_item` no tiene `guia_id`,
 * solo `pieza_id`/`contenedor_id`): se agregan TODAS sus piezas (viajan
 * juntas; en destino se cuenta cada una). Misma regla de negocio que antes: solo interdepartamentales
 * (departamento de origen/destino de la guía == el de las sucursales del
 * manifiesto, vía `ciudad.departamento`) y mientras el manifiesto sigue
 * ABIERTO.
 */
class AddGuiaToManifiestoAction
{
    public function handle(Manifiesto $manifiesto, Guia $guia): Guia
    {
        if ($manifiesto->estado !== 'ABIERTO') {
            throw ValidationException::withMessages([
                'manifiesto' => ['Este manifiesto ya salió de bodega, no se le pueden agregar más guías.'],
            ]);
        }

        $piezaIds = $guia->piezas->pluck('id');
        if ($piezaIds->isEmpty()) {
            throw ValidationException::withMessages([
                'guia' => ['Esta guía no tiene ninguna pieza.'],
            ]);
        }

        $existentes = ManifiestoItem::whereIn('pieza_id', $piezaIds)->get(['pieza_id', 'manifiesto_id']);
        if ($existentes->contains(fn ($i) => $i->manifiesto_id !== $manifiesto->id)) {
            throw ValidationException::withMessages([
                'guia' => ['Esta guía ya está en otro manifiesto.'],
            ]);
        }
        $faltan = $piezaIds->diff($existentes->pluck('pieza_id'));
        if ($faltan->isEmpty()) {
            return $guia;
        }

        $guia->loadMissing('ciudadOrigen', 'ciudadDestino');
        $manifiesto->loadMissing('sucursalOrigen.ciudad', 'sucursalDestino.ciudad');

        if ($guia->ciudadOrigen->departamento !== $manifiesto->sucursalOrigen->ciudad->departamento
            || $guia->ciudadDestino->departamento !== $manifiesto->sucursalDestino->ciudad->departamento) {
            throw ValidationException::withMessages([
                'guia' => ['La ruta de la guía no coincide con la del manifiesto.'],
            ]);
        }

        foreach ($faltan as $piezaId) {
            ManifiestoItem::create(['manifiesto_id' => $manifiesto->id, 'pieza_id' => $piezaId]);
        }

        return $guia;
    }
}
