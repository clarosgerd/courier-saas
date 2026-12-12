<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Con la sesión de Postgres en UTC (2026_12_10_100000_zona_horaria_utc), `current_date` es la fecha
 * UTC: de 20:00 a 24:00 en La Paz ya es el día siguiente. Las funciones que comparan contra "hoy"
 * pasan a usar la fecha de Bolivia. Se reescribe la definición vigente de cada función (solo cambia
 * `current_date`), así no se duplica el cuerpo.
 */
return new class extends Migration
{
    private const FUNCIONES = ['fn_valida_cambio_destinatario()', 'fn_valida_seguridad_vuelo()'];

    private const HOY_BOLIVIA = "(now() AT TIME ZONE 'America/La_Paz')::date";

    public function up(): void
    {
        $this->reemplazar('current_date', self::HOY_BOLIVIA);
    }

    public function down(): void
    {
        $this->reemplazar(self::HOY_BOLIVIA, 'current_date');
    }

    private function reemplazar(string $de, string $a): void
    {
        foreach (self::FUNCIONES as $funcion) {
            $definicion = (string) DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS d', [$funcion])->d;
            if (! str_contains($definicion, $de)) {
                throw new RuntimeException("{$funcion} no tiene «{$de}»: revisar antes de migrar.");
            }
            DB::unprepared(str_replace($de, $a, $definicion));
        }
    }
};
