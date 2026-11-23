<?php

namespace App\Support\Tarifas;

/**
 * Reglas de una lista de tramos "desde/hasta" (rangos de peso de `tarifa_rango`, tramos de km de
 * `tarifa_distancia`): `hasta` vacío = sin tope, solo el último puede no tener tope, y no se pueden
 * superponer -- `TarifaResolver` elige UN tramo por peso/km, con superposición el precio dependería
 * del orden de las filas. Tocar la frontera (hasta 1 / desde 1) sí se permite: ahí gana el de abajo.
 */
class TramosValidator
{
    /**
     * @param  list<array{desde: mixed, hasta: mixed}>  $filas  ya validadas como numéricas
     * @return list<string> errores, vacío si está todo bien
     */
    public static function errores(array $filas, string $unidad): array
    {
        $ordenadas = collect($filas)->map(fn ($f) => ['desde' => (float) $f['desde'], 'hasta' => self::tope($f['hasta'])])
            ->sortBy('desde')->values();
        $errores = [];

        foreach ($ordenadas as $i => $fila) {
            $etiqueta = self::etiqueta($fila, $unidad);
            if ($fila['hasta'] !== null && $fila['hasta'] <= $fila['desde']) {
                $errores[] = "En {$etiqueta}, el \"hasta\" tiene que ser mayor que el \"desde\".";
            }
            $anterior = $ordenadas[$i - 1] ?? null;
            if ($anterior && $anterior['hasta'] === null) {
                $errores[] = 'Solo el último tramo puede quedar sin tope ("hasta" vacío).';
            } elseif ($anterior && $fila['desde'] < $anterior['hasta']) {
                $errores[] = self::etiqueta($anterior, $unidad)." se superpone con {$etiqueta}.";
            }
        }

        return array_values(array_unique($errores));
    }

    /** @return list<string> huecos entre tramos: pesos/km que no tienen precio (aviso, no error) */
    public static function huecos(array $filas, string $unidad): array
    {
        $ordenadas = collect($filas)->map(fn ($f) => ['desde' => (float) $f['desde'], 'hasta' => self::tope($f['hasta'])])
            ->sortBy('desde')->values();
        $huecos = [];
        if ($ordenadas->isNotEmpty() && $ordenadas[0]['desde'] > 0) {
            $huecos[] = "De 0 a {$ordenadas[0]['desde']} {$unidad} no hay precio.";
        }
        foreach ($ordenadas as $i => $fila) {
            $siguiente = $ordenadas[$i + 1] ?? null;
            if ($siguiente && $fila['hasta'] !== null && $siguiente['desde'] > $fila['hasta']) {
                $huecos[] = "Entre {$fila['hasta']} y {$siguiente['desde']} {$unidad} no hay precio.";
            }
        }
        $ultima = $ordenadas->last();
        if ($ultima && $ultima['hasta'] !== null) {
            $huecos[] = "Más de {$ultima['hasta']} {$unidad} no tiene precio.";
        }

        return $huecos;
    }

    private static function tope(mixed $valor): ?float
    {
        return $valor === null || $valor === '' ? null : (float) $valor;
    }

    private static function etiqueta(array $fila, string $unidad): string
    {
        return "el tramo {$fila['desde']}–".($fila['hasta'] ?? '∞')." {$unidad}";
    }
}
