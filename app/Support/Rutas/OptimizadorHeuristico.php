<?php

namespace App\Support\Rutas;

use Illuminate\Support\Carbon;

/**
 * Optimizador propio (sin servicios externos) para rutas de reparto urbano de decenas de paradas.
 *
 * 1. Vecino más cercano con ventanas: desde la posición actual elige la parada factible (llega antes
 *    del fin de su ventana) que se puede atender más temprano (si llega antes de que abra, espera);
 *    a igual hora, la más cercana. Si ninguna es factible, la más cercana (queda fuera de ventana).
 * 2. 2-opt: invierte tramos del recorrido mientras baje la distancia sin agregar paradas fuera de
 *    ventana.
 *
 * Distancia: línea recta (haversine) × factor de calles; tiempo = distancia / velocidad media +
 * minutos fijos por parada.
 */
class OptimizadorHeuristico implements OptimizadorRutas
{
    /** Las calles no son línea recta: factor promedio de una ciudad. */
    public const FACTOR_CALLES = 1.3;

    private const MAX_ITERACIONES_2OPT = 50;

    public function optimizar(array $inicio, array $paradas, Carbon $salida, array $opciones): array
    {
        $porId = [];
        foreach ($paradas as $p) {
            $porId[$p['id']] = $p;
        }
        $orden = $this->vecinoMasCercano($inicio, $porId, $salida, $opciones);
        $orden = $this->dosOpt($inicio, $porId, $orden, $salida, $opciones);

        return $this->evaluar($inicio, $porId, $orden, $salida, $opciones);
    }

    public function horario(array $inicio, array $paradas, Carbon $salida, array $opciones): array
    {
        $porId = [];
        foreach ($paradas as $p) {
            $porId[$p['id']] = $p;
        }

        return $this->evaluar($inicio, $porId, array_keys($porId), $salida, $opciones);
    }

    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371 * asin(min(1, sqrt($a))) * self::FACTOR_CALLES;
    }

    private function vecinoMasCercano(array $inicio, array $porId, Carbon $salida, array $o): array
    {
        $pendientes = $porId;
        $orden = [];
        [$lat, $lng, $t] = [$inicio['lat'], $inicio['lng'], $salida->copy()];
        while ($pendientes) {
            $mejor = null;
            foreach ($pendientes as $id => $p) {
                $km = self::km($lat, $lng, $p['lat'], $p['lng']);
                $llegada = $t->copy()->addSeconds((int) round($km / $o['velocidad_kmh'] * 3600));
                $inicioAtencion = isset($p['desde']) && $p['desde'] && $llegada->lt($p['desde']) ? $p['desde']->copy() : $llegada;
                $factible = ! (isset($p['hasta']) && $p['hasta'] && $inicioAtencion->gt($p['hasta']));
                $clave = [$factible ? 0 : 1, $factible ? $inicioAtencion->getTimestamp() : 0, $km];
                if ($mejor === null || $clave < $mejor['clave']) {
                    $mejor = ['id' => $id, 'clave' => $clave, 'inicio' => $inicioAtencion];
                }
            }
            $p = $pendientes[$mejor['id']];
            $orden[] = $mejor['id'];
            unset($pendientes[$mejor['id']]);
            [$lat, $lng] = [$p['lat'], $p['lng']];
            $t = $mejor['inicio']->copy()->addMinutes($o['minutos_por_parada']);
        }

        return $orden;
    }

    private function dosOpt(array $inicio, array $porId, array $orden, Carbon $salida, array $o): array
    {
        $n = count($orden);
        if ($n < 4) {
            return $orden;
        }
        $actual = $this->evaluar($inicio, $porId, $orden, $salida, $o);
        for ($it = 0; $it < self::MAX_ITERACIONES_2OPT; $it++) {
            $mejoro = false;
            for ($i = 0; $i < $n - 1; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    $nuevo = [...array_slice($orden, 0, $i), ...array_reverse(array_slice($orden, $i, $k - $i + 1)), ...array_slice($orden, $k + 1)];
                    $r = $this->evaluar($inicio, $porId, $nuevo, $salida, $o);
                    if (count($r['fuera_ventana']) <= count($actual['fuera_ventana']) && $r['km'] < $actual['km'] - 0.001) {
                        [$orden, $actual, $mejoro] = [$nuevo, $r, true];
                    }
                }
            }
            if (! $mejoro) {
                break;
            }
        }

        return $orden;
    }

    private function evaluar(array $inicio, array $porId, array $orden, Carbon $salida, array $o): array
    {
        [$lat, $lng, $t, $km] = [$inicio['lat'], $inicio['lng'], $salida->copy(), 0.0];
        $eta = [];
        $fuera = [];
        foreach ($orden as $id) {
            $p = $porId[$id];
            $tramo = self::km($lat, $lng, $p['lat'], $p['lng']);
            $km += $tramo;
            $t = $t->copy()->addSeconds((int) round($tramo / $o['velocidad_kmh'] * 3600));
            if (! empty($p['desde']) && $t->lt($p['desde'])) {
                $t = $p['desde']->copy();
            }
            if (! empty($p['hasta']) && $t->gt($p['hasta'])) {
                $fuera[] = $id;
            }
            $eta[$id] = $t->copy();
            $t = $t->copy()->addMinutes($o['minutos_por_parada']);
            [$lat, $lng] = [$p['lat'], $p['lng']];
        }

        return ['orden' => array_values($orden), 'eta' => $eta, 'fuera_ventana' => $fuera, 'km' => round($km, 2),
            'minutos' => (int) round(($t->getTimestamp() - $salida->getTimestamp()) / 60), 'fin' => $t];
    }
}
