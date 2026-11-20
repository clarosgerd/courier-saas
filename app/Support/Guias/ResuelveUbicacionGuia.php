<?php

namespace App\Support\Guias;

use App\Models\Branch;
use App\Models\Ciudad;
use Illuminate\Support\Facades\Log;

/**
 * Fase 2b -- la API todavía recibe `origin_city`/`destination_city` como
 * texto libre (igual que `shipments`, no se cambió el contrato de entrada
 * para no romper a los comercios que ya integran), pero `guia` exige
 * `ciudad_origen_id`/`ciudad_destino_id` reales. Mismo criterio de resguardo
 * que la migración de datos de la fase 2
 * (`2026_11_20_107000_migrate_shipments_to_guia_pieza.php`): match por
 * nombre, y si no hay, la primera ciudad/sucursal activa en vez de reventar
 * -- un courier real no puede dejar de admitir un envío porque el texto de
 * la ciudad no calzó exacto con el catálogo.
 */
class ResuelveUbicacionGuia
{
    public function ciudadId(?string $nombre, string $referenciaParaElLog = ''): int
    {
        if ($nombre) {
            $ciudadId = Ciudad::whereRaw('lower(nombre) = lower(?)', [$nombre])->value('id');
            if ($ciudadId) {
                return $ciudadId;
            }
        }

        Log::warning("ResuelveUbicacionGuia: ciudad '{$nombre}' ({$referenciaParaElLog}) no coincide con el catálogo, se usa el resguardo");

        return Ciudad::orderBy('id')->value('id')
            ?? throw new \RuntimeException('No hay ninguna ciudad sembrada en este tenant (fase 1 debería haberlas sembrado).');
    }

    public function sucursalPorDefectoId(): int
    {
        return Branch::query()->orderBy('id')->value('id')
            ?? Branch::create(['name' => 'Sucursal Principal', 'tipo' => 'OFICINA', 'city' => 'N/D', 'address' => 'N/D'])->id;
    }
}
