<?php

namespace App\Actions;

use App\Models\ManifiestoItem;
use Illuminate\Validation\ValidationException;

/**
 * Paso granular nuevo que `Manifest` viejo no tenía (no existía el concepto
 * de pieza individual, solo guía): marca una pieza/contenedor puntual como
 * físicamente recibida durante el conteo en la bodega de destino -- recién
 * después de esto, `ReceiveManifiestoFisicaAction` (fn_recepcion_fisica_cerrar)
 * cierra el despacho y convierte en FALTANTE lo que nadie escaneó.
 */
class ReceiveManifiestoItemAction
{
    public function handle(ManifiestoItem $item, int $usuarioId): ManifiestoItem
    {
        if ($item->estado !== 'RECIBIDO_TEORICO') {
            throw ValidationException::withMessages([
                'item' => ['Este ítem todavía no pasó por la recepción teórica del despacho.'],
            ]);
        }

        $item->update([
            'estado' => 'RECIBIDO',
            'recibido_fisico_en' => now(),
            'recibido_fisico_por' => $usuarioId,
        ]);

        return $item;
    }
}
