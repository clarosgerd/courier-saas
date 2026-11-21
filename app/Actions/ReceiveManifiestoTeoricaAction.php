<?php

namespace App\Actions;

use App\Models\Manifiesto;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza la primera mitad de ReceiveManifestAction (T19) -- cutover a
 * `fn_recepcion_teorica()` real de Postgres (fase 6): "todo lo que salió,
 * llegó" -- pasa cada `manifiesto_item` de CARGADO a RECIBIDO_TEORICO para
 * TODOS los manifiestos que viajaban en el mismo `despacho` (no solo este).
 * El segundo paso real (recepción física, pieza por pieza) es
 * `ReceiveManifiestoItemAction` + `ReceiveManifiestoFisicaAction` -- dos
 * pasos donde `Manifest` viejo solo tenía uno.
 */
class ReceiveManifiestoTeoricaAction
{
    public function handle(Manifiesto $manifiesto, int $usuarioId): Manifiesto
    {
        $despacho = $manifiesto->despachos()->orderByPivot('orden', 'desc')->first();
        if (! $despacho) {
            throw ValidationException::withMessages([
                'manifiesto' => ['Este manifiesto todavía no fue despachado.'],
            ]);
        }

        // fn_recepcion_teorica() hace su propio UPDATE de `manifiesto`/`despacho`
        // por SQL directo -- hay que refrescar después de llamarla, mismo
        // motivo ya documentado para fn_confirmar_preguia/fn_valida_cambio_destinatario.
        $despacho->recepcionTeorica($usuarioId);

        return $manifiesto->refresh();
    }
}
