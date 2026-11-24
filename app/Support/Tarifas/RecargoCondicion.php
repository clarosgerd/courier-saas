<?php

namespace App\Support\Tarifas;

/**
 * ADM-09 -- la `condicion` JSONB de un recargo: el "constructor simple" de la spec, limitado a lo
 * que `TarifaResolver::aplicaCondicion()` sabe evaluar (si una clave no la evalúa el motor, no se
 * acepta: un recargo con una condición ignorada se cobraría siempre).
 *
 * - `largo_cm_mayor`: la pieza mide más de N cm de largo.
 * - `peso_kg_mayor`: la pieza pesa más de N kg.
 * - `dia_semana`: lista de días ISO (1 = lunes ... 7 = domingo).
 * - `solo_cod`: solo envíos contra entrega.
 * - `zona_extendida`: la entrega cae en una zona de reparto marcada como extendida.
 * - `sobre`: base del porcentaje -- `flete` (default) o `monto_cod`.
 *
 * Sin condiciones = se aplica a todos los envíos.
 */
class RecargoCondicion
{
    private const DIAS = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

    public static function reglas(): array
    {
        return [
            'condicion' => ['sometimes', 'nullable', 'array:largo_cm_mayor,peso_kg_mayor,dia_semana,solo_cod,zona_extendida,sobre'],
            'condicion.largo_cm_mayor' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:10000'],
            'condicion.peso_kg_mayor' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000'],
            'condicion.dia_semana' => ['sometimes', 'nullable', 'array', 'min:1', 'max:7'],
            'condicion.dia_semana.*' => ['integer', 'between:1,7', 'distinct'],
            'condicion.solo_cod' => ['sometimes', 'boolean'],
            'condicion.zona_extendida' => ['sometimes', 'boolean'],
            'condicion.sobre' => ['sometimes', 'in:flete,monto_cod'],
        ];
    }

    /** Saca vacíos y defaults, tipa los valores; null si no queda ninguna condición. */
    public static function normalizar(?array $condicion): ?array
    {
        $c = [];
        foreach (['largo_cm_mayor', 'peso_kg_mayor'] as $clave) {
            if (isset($condicion[$clave])) {
                $c[$clave] = (float) $condicion[$clave];
            }
        }
        if (! empty($condicion['dia_semana'])) {
            $c['dia_semana'] = collect($condicion['dia_semana'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all();
        }
        if (! empty($condicion['solo_cod'])) {
            $c['solo_cod'] = true;
        }
        if (! empty($condicion['zona_extendida'])) {
            $c['zona_extendida'] = true;
        }
        if (($condicion['sobre'] ?? 'flete') === 'monto_cod') {
            $c['sobre'] = 'monto_cod';
        }

        return $c === [] ? null : $c;
    }

    /** "si la pieza mide más de 120 cm de largo y solo contra entrega" -- para la tabla de la app. */
    public static function describir(?array $condicion): string
    {
        if (! $condicion) {
            return 'Todos los envíos';
        }

        $partes = [];
        if (isset($condicion['largo_cm_mayor'])) {
            $partes[] = 'la pieza mide más de '.self::numero($condicion['largo_cm_mayor']).' cm de largo';
        }
        if (isset($condicion['peso_kg_mayor'])) {
            $partes[] = 'la pieza pesa más de '.self::numero($condicion['peso_kg_mayor']).' kg';
        }
        if (! empty($condicion['dia_semana'])) {
            $dias = collect($condicion['dia_semana'])->map(fn ($d) => self::DIAS[$d] ?? $d)->all();
            $partes[] = 'es '.(count($dias) > 1 ? implode(', ', array_slice($dias, 0, -1)).' o '.end($dias) : $dias[0]);
        }
        if (! empty($condicion['solo_cod'])) {
            $partes[] = 'es contra entrega';
        }
        if (! empty($condicion['zona_extendida'])) {
            $partes[] = 'la entrega es en zona extendida';
        }

        $texto = $partes ? 'Si '.implode(' y ', $partes) : 'Todos los envíos';

        return ($condicion['sobre'] ?? null) === 'monto_cod' ? "{$texto} (sobre el monto a cobrar)" : $texto;
    }

    private static function numero(float|int $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
