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
    /** "Hoy" de la operación: la fecha de La Paz (en UTC, después de las 20:00 ya sería mañana). */
    public static function hoy(): string
    {
        return now()->setTimezone('America/La_Paz')->toDateString();
    }

    /** La jornada en curso del mensajero: la abierta (aunque haya empezado ayer) o, si no, la de hoy. */
    public static function actual(int $userId): ?Jornada
    {
        return Jornada::where('user_id', $userId)->where('estado', 'ABIERTA')->latest('id')->first()
            ?? Jornada::where('user_id', $userId)->whereDate('fecha', self::hoy())->latest('id')->first();
    }

    public function paraCourier(int $userId, int $sucursalFallbackId): Jornada
    {
        return self::actual($userId) ?? Jornada::firstOrCreate(
            ['user_id' => $userId, 'fecha' => self::hoy()],
            ['sucursal_id' => $sucursalFallbackId, 'inicio' => now()],
        );
    }
}
