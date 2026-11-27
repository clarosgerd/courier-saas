<?php

namespace App\Support\Rutas;

use Illuminate\Support\Carbon;

/**
 * StageLOG · LOG-04: ordena las paradas de una ruta de entrega. La implementación por defecto es
 * `OptimizadorHeuristico` (PHP, línea recta); se puede cambiar por VROOM/OSRM o Google Route
 * Optimization registrando otra en el contenedor sin tocar el planificador.
 */
interface OptimizadorRutas
{
    /**
     * @param  array{lat: float, lng: float}  $inicio  de dónde sale (la sucursal)
     * @param  list<array{id: int|string, lat: float, lng: float, desde?: Carbon|null, hasta?: Carbon|null}>  $paradas
     * @param  Carbon  $salida  hora de salida (La Paz)
     * @param  array{velocidad_kmh: float, minutos_por_parada: int}  $opciones
     * @return array{orden: list<int|string>, eta: array<int|string, Carbon>, fuera_ventana: list<int|string>, km: float, minutos: int, fin: Carbon}
     */
    public function optimizar(array $inicio, array $paradas, Carbon $salida, array $opciones): array;

    /**
     * Horario de una ruta con el orden dado (sin reordenar): ETA, fuera de ventana, km y duración.
     *
     * @return array{orden: list<int|string>, eta: array<int|string, Carbon>, fuera_ventana: list<int|string>, km: float, minutos: int, fin: Carbon}
     */
    public function horario(array $inicio, array $paradas, Carbon $salida, array $opciones): array;
}
