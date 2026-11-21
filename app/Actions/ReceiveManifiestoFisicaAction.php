<?php

namespace App\Actions;

use App\Models\Manifiesto;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza la segunda mitad de ReceiveManifestAction (T19) -- cutover a
 * `fn_recepcion_fisica_cerrar()` real de Postgres (fase 6): cierra el
 * despacho, marcando FALTANTE lo que nadie escaneó con
 * `ReceiveManifiestoItemAction`. A propósito NO cambia el estado de cada
 * guía (mismo criterio que `ReceiveManifestAction` original: llegar a la
 * bodega de destino no es lo mismo que entregarse al destinatario final).
 */
class ReceiveManifiestoFisicaAction
{
    public function handle(Manifiesto $manifiesto, int $usuarioId): Manifiesto
    {
        $despacho = $manifiesto->despachos()->orderByPivot('orden', 'desc')->first();
        if (! $despacho || ! $despacho->recepcion_teorica_en) {
            throw ValidationException::withMessages([
                'manifiesto' => ['Este manifiesto todavía no pasó por la recepción teórica.'],
            ]);
        }

        $despacho->cerrarRecepcionFisica($usuarioId);

        return $manifiesto->refresh();
    }
}
