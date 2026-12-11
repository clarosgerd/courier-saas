<?php

namespace App\Support\Log;

use App\Models\Jornada;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Posición de los mensajeros (StageMESSENGER la reporta; StageLOG y StageCLI la muestran).
 *
 * El celular manda lotes (si estuvo sin señal manda lo acumulado). Se guarda cada punto y se
 * actualiza la última posición del usuario si el punto es más nuevo. Si se movió más de 50 m
 * desde la anterior, `ultimo_movimiento_en` avanza: así se sabe si está detenido.
 *
 * Fechas: el celular manda ISO 8601 con zona; se guardan como el resto de la app (hora de pared
 * UTC, `Y-m-d H:i:s`).
 */
class PosicionesMensajero
{
    /** Metros que cuentan como "se movió". */
    public const MOVIMIENTO_M = 50;

    /** Sin posición en este tiempo: "sin señal". */
    public const SIN_SENAL_MIN = 5;

    /** Sin moverse en este tiempo: "detenido". */
    public const DETENIDO_MIN = 15;

    /** @param  list<array{lat: float, lng: float, registrado_en: string, precision_m?: float|null, velocidad_kmh?: float|null, bateria?: int|null}>  $puntos */
    public function registrar(User $user, array $puntos): int
    {
        $jornada = Jornada::where('user_id', $user->id)->where('estado', 'ABIERTA')->latest('id')->value('id');
        $puntos = collect($puntos)->map(fn ($p) => [...$p, 'registrado_en' => Carbon::parse($p['registrado_en'])->utc()->format('Y-m-d H:i:s')])
            ->unique('registrado_en')->sortBy('registrado_en')->values();

        return DB::transaction(function () use ($user, $puntos, $jornada) {
            foreach ($puntos as $p) {
                // Sin duplicados: si el celular reenvía un lote (se cortó la señal antes de recibir la
                // respuesta), los puntos que ya llegaron se ignoran (índice único usuario + hora).
                DB::table('posicion_mensajero')->insertOrIgnore([
                    'user_id' => $user->id, 'jornada_id' => $jornada,
                    'punto' => DB::raw(sprintf("ST_GeogFromText('POINT(%F %F)')", $p['lng'], $p['lat'])),
                    'precision_m' => $p['precision_m'] ?? null, 'velocidad_kmh' => $p['velocidad_kmh'] ?? null, 'bateria' => $p['bateria'] ?? null,
                    'registrado_en' => $p['registrado_en'], 'recibido_en' => now()->format('Y-m-d H:i:s'),
                ]);
            }

            // La última (solo si es más nueva que la que ya tenía: los lotes pueden llegar desordenados).
            $ultimo = $puntos->last();
            $actual = DB::selectOne('select ultima_posicion_en as en, ST_X(ultima_posicion::geometry) as lng, ST_Y(ultima_posicion::geometry) as lat, ultimo_movimiento_en as mov from users where id = ?', [$user->id]);
            if ($actual->en && substr((string) $actual->en, 0, 19) >= $ultimo['registrado_en']) {
                return $puntos->count();
            }
            $movio = $actual->lat === null || self::metros((float) $actual->lat, (float) $actual->lng, (float) $ultimo['lat'], (float) $ultimo['lng']) > self::MOVIMIENTO_M;
            DB::table('users')->where('id', $user->id)->update([
                'ultima_posicion' => DB::raw(sprintf("ST_GeogFromText('POINT(%F %F)')", $ultimo['lng'], $ultimo['lat'])),
                'ultima_posicion_en' => $ultimo['registrado_en'],
                'ultimo_movimiento_en' => $movio || ! $actual->mov ? $ultimo['registrado_en'] : substr((string) $actual->mov, 0, 19),
                'ultima_bateria' => $ultimo['bateria'] ?? null,
            ]);

            return $puntos->count();
        });
    }

    /**
     * Última posición y estado de un mensajero: EN_RUTA, DETENIDO (más de 15 min sin moverse) o
     * SIN_SENAL (más de 5 min sin reportar, o nunca).
     *
     * @return array{lat: float|null, lng: float|null, en: string|null, bateria: int|null, estado: string, minutos_sin_reportar: int|null}
     */
    public static function estado(object $fila): array
    {
        $ahora = now()->format('Y-m-d H:i:s');
        $en = $fila->ultima_posicion_en ? substr((string) $fila->ultima_posicion_en, 0, 19) : null;
        $mov = $fila->ultimo_movimiento_en ? substr((string) $fila->ultimo_movimiento_en, 0, 19) : null;
        $min = fn (?string $t) => $t ? intdiv(max(0, strtotime($ahora) - strtotime($t)), 60) : null;

        return [
            'lat' => isset($fila->lat) ? (float) $fila->lat : null,
            'lng' => isset($fila->lng) ? (float) $fila->lng : null,
            'en' => $en,
            'bateria' => isset($fila->ultima_bateria) ? (int) $fila->ultima_bateria : null,
            'estado' => match (true) {
                ! $en || $min($en) >= self::SIN_SENAL_MIN => 'SIN_SENAL',
                $mov && $min($mov) >= self::DETENIDO_MIN => 'DETENIDO',
                default => 'EN_RUTA',
            },
            'minutos_sin_reportar' => $min($en),
        ];
    }

    /** Columnas para leer la posición con `estado()`. */
    public const COLUMNAS = 'users.ultima_posicion_en, users.ultimo_movimiento_en, users.ultima_bateria, ST_Y(users.ultima_posicion::geometry) as lat, ST_X(users.ultima_posicion::geometry) as lng';

    public static function metros(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Borra las posiciones de más de `$dias` días. */
    public function depurar(int $dias = 30): int
    {
        return DB::table('posicion_mensajero')->where('registrado_en', '<', now()->subDays($dias)->format('Y-m-d H:i:s'))->delete();
    }
}
