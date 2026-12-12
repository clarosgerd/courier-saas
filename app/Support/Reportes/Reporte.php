<?php

namespace App\Support\Reportes;

use App\Support\Calendario\Calendario;
use Illuminate\Support\Carbon;

/**
 * StageADMIN · ADM-17 -- un reporte del catálogo: filtros, columnas y filas. Las filas son arrays
 * con las claves de `columnas()`; se generan con `filas()` (iterable, para exportar sin cargar todo
 * en memoria). Filtros comunes: rango de fechas (default últimos 30 días).
 */
abstract class Reporte
{
    abstract public function clave(): string;

    abstract public function nombre(): string;

    abstract public function descripcion(): string;

    /** @return array<string, string> clave => título de la columna */
    abstract public function columnas(): array;

    /** @return iterable<array<string, mixed>> */
    abstract public function filas(array $filtros): iterable;

    /** Reglas de los filtros propios (además de desde/hasta). */
    public function reglas(): array
    {
        return [];
    }

    /** Resumen opcional (totales) que acompaña la vista previa y el PDF. */
    public function resumen(array $filtros): array
    {
        return [];
    }

    public function reglasCompletas(): array
    {
        return [
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date', 'after_or_equal:desde'],
            ...$this->reglas(),
        ];
    }

    /**
     * Los días de Bolivia como instantes UTC, para comparar contra columnas de instante.
     *
     * @return array{0: Carbon, 1: Carbon} [desde 00:00, hasta exclusivo (día siguiente 00:00)]
     */
    protected function rango(array $f): array
    {
        $hasta = Carbon::parse($f['hasta'] ?? Calendario::hoy())->startOfDay();
        $desde = Carbon::parse($f['desde'] ?? $hasta->copy()->subDays(29))->startOfDay();

        return [Calendario::inicioDelDia($desde), Calendario::inicioDelDia($hasta->copy()->addDay())];
    }

    /** Un instante (UTC) en hora de Bolivia. */
    protected function fecha(mixed $valor, string $formato = 'Y-m-d H:i'): ?string
    {
        return $valor ? Carbon::parse($valor instanceof \DateTimeInterface ? $valor : (string) $valor, 'UTC')->setTimezone(Calendario::ZONA)->format($formato) : null;
    }
}
