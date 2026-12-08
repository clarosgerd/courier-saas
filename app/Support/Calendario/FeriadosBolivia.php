<?php

namespace App\Support\Calendario;

use Illuminate\Support\Carbon;

/**
 * Feriados de Bolivia de un año, para importarlos de una vez (la empresa los revisa y corrige en
 * StageADMIN: el gobierno puede declarar otros o mover alguno).
 *
 * - Nacionales: fijos, Carnaval (lunes y martes), Viernes Santo y Corpus Christi (según la Pascua).
 *   Los fijos que caen en domingo se pasan al lunes siguiente.
 * - Departamentales: el aniversario de cada departamento (solo cuenta en sus ciudades).
 */
class FeriadosBolivia
{
    /** mes-día → nombre */
    private const NACIONALES_FIJOS = [
        '01-01' => 'Año Nuevo',
        '01-22' => 'Día del Estado Plurinacional',
        '05-01' => 'Día del Trabajo',
        '06-21' => 'Año Nuevo Andino Amazónico',
        '08-06' => 'Día de la Independencia',
        '11-02' => 'Día de Todos los Difuntos',
        '12-25' => 'Navidad',
    ];

    /** departamento (como en `ciudad.departamento`) → [mes-día, nombre] */
    public const DEPARTAMENTALES = [
        'Oruro' => ['02-10', 'Aniversario de Oruro'],
        'Tarija' => ['04-15', 'Aniversario de Tarija'],
        'Chuquisaca' => ['05-25', 'Aniversario de Chuquisaca'],
        'La Paz' => ['07-16', 'Aniversario de La Paz'],
        'Cochabamba' => ['09-14', 'Aniversario de Cochabamba'],
        'Santa Cruz' => ['09-24', 'Aniversario de Santa Cruz'],
        'Pando' => ['09-24', 'Aniversario de Pando'],
        'Potosí' => ['11-10', 'Aniversario de Potosí'],
        'Beni' => ['11-18', 'Aniversario de Beni'],
    ];

    /** @return list<array{fecha: string, nombre: string, departamento: string|null}> ordenados por fecha */
    public static function delAnio(int $anio): array
    {
        $lista = [];
        foreach (self::NACIONALES_FIJOS as $md => $nombre) {
            $dia = Carbon::parse("{$anio}-{$md}");
            if ($dia->isSunday()) {
                $dia->addDay();
                $nombre .= ' (se pasa al lunes)';
            }
            $lista[] = ['fecha' => $dia->toDateString(), 'nombre' => $nombre, 'departamento' => null];
        }

        $pascua = self::pascua($anio);
        foreach ([-48 => 'Carnaval (lunes)', -47 => 'Carnaval (martes)', -2 => 'Viernes Santo', 60 => 'Corpus Christi'] as $dias => $nombre) {
            $lista[] = ['fecha' => $pascua->copy()->addDays($dias)->toDateString(), 'nombre' => $nombre, 'departamento' => null];
        }

        foreach (self::DEPARTAMENTALES as $departamento => [$md, $nombre]) {
            $lista[] = ['fecha' => "{$anio}-{$md}", 'nombre' => $nombre, 'departamento' => $departamento];
        }

        usort($lista, fn ($a, $b) => [$a['fecha'], $a['departamento'] ?? ''] <=> [$b['fecha'], $b['departamento'] ?? '']);

        return $lista;
    }

    /** Domingo de Pascua (calendario gregoriano, algoritmo de Meeus/Jones/Butcher). */
    public static function pascua(int $anio): Carbon
    {
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::create($anio, $mes, $dia)->startOfDay();
    }
}
