<?php

namespace App\Support\Jornadas;

use App\Models\Jornada;

/**
 * Diseño nuevo (no traducción de una función de Postgres existente, a
 * diferencia del resto de los wirings de esta sesión): `jornada` (fase 5)
 * no tenía ningún "abrir turno" en la aplicación -- nada creaba una fila
 * todavía. Mismo criterio de resguardo que `ResuelveUbicacionGuia`/
 * `RangoNumeracion::reservarNumero()`: auto-crear en el primer uso real del
 * día en vez de exigir un paso explícito de "clock in" que esta vuelta no
 * pide construir.
 */
class ResuelveJornadaDelDia
{
    public function paraCourier(int $userId, int $sucursalFallbackId): Jornada
    {
        return Jornada::firstOrCreate(
            ['user_id' => $userId, 'fecha' => now()->toDateString()],
            ['sucursal_id' => $sucursalFallbackId, 'inicio' => now()],
        );
    }
}
