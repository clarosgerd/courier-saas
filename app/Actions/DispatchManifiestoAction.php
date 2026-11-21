<?php

namespace App\Actions;

use App\Models\Despacho;
use App\Models\Manifiesto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Reemplaza DispatchManifestAction (T19/fase 2b) -- cutover a `manifiesto`+
 * `despacho` (fase 6). A diferencia del `Manifest` viejo (que solo tenía
 * `status`/`dispatched_at` en la propia tabla), despachar ahora crea un
 * `despacho` real (transportista+vehículo, sin el motor de `fn_plan_tramos`/
 * transbordo multi-tramo -- eso queda para cuando haga falta consolidación
 * entre varios hubs, fuera de alcance de este cutover) y lo liga al
 * manifiesto vía `despacho_manifiesto` (orden 1, un solo tramo directo).
 */
class DispatchManifiestoAction
{
    /** @param  array{transportista_id: int, vehiculo_id?: ?int, itinerario_id?: ?int}  $data */
    public function handle(Manifiesto $manifiesto, array $data, RecordGuiaEventoAction $evento): Manifiesto
    {
        if ($manifiesto->estado !== 'ABIERTO') {
            throw ValidationException::withMessages([
                'manifiesto' => ['Este manifiesto ya salió de bodega.'],
            ]);
        }

        $guias = $manifiesto->guias();
        if ($guias->isEmpty()) {
            throw ValidationException::withMessages([
                'manifiesto' => ['Un manifiesto no puede salir de bodega sin guías.'],
            ]);
        }

        $despacho = Despacho::create([
            'transportista_id' => $data['transportista_id'],
            'vehiculo_id' => $data['vehiculo_id'] ?? null,
            'itinerario_id' => $data['itinerario_id'] ?? null,
            'sucursal_origen_id' => $manifiesto->sucursal_origen_id,
            'sucursal_destino_id' => $manifiesto->sucursal_destino_id,
            'salida_en' => now(),
            'estado' => 'EN_TRANSITO',
        ]);
        $manifiesto->despachos()->attach($despacho->id, ['orden' => 1]);

        $manifiesto->update(['estado' => 'EN_TRANSITO', 'emitido_en' => now(), 'emitido_por' => Auth::id()]);

        // Una por una (no un UPDATE masivo) para que el trigger de evento_tracking
        // y la notificación de cada guía disparen individualmente (T18/T20) --
        // mismo criterio que DispatchManifestAction.
        $guias->each(fn ($guia) => $evento->handle($guia, ['estado' => 'DES']));

        return $manifiesto;
    }
}
