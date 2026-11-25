<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Caja del mostrador: ahora muestra lo no rendido aunque sea de días anteriores (antes solo "hoy").
 * Los cobros cerrados con la lógica vieja (por horario, antes de que existiera `pago.arqueo_id`)
 * no tienen arqueo y volverían a aparecer como pendientes: se atan al cierre que los rindió, que es
 * el primer cierre de mostrador del mismo operador, sucursal y día hecho después del cobro.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            UPDATE pago p SET arqueo_id = (
                SELECT a.id FROM arqueo a
                WHERE a.jornada_id IS NULL AND a.responsable_id = p.cobrado_por AND a.sucursal_id = p.sucursal_id
                  AND a.realizado_en >= p.pagado_en AND a.realizado_en::date = p.pagado_en::date
                ORDER BY a.realizado_en, a.id LIMIT 1)
            WHERE p.arqueo_id IS NULL AND p.jornada_id IS NULL AND p.concepto IN ('FLETE', 'COD')
              AND EXISTS (
                SELECT 1 FROM arqueo a
                WHERE a.jornada_id IS NULL AND a.responsable_id = p.cobrado_por AND a.sucursal_id = p.sucursal_id
                  AND a.realizado_en >= p.pagado_en AND a.realizado_en::date = p.pagado_en::date)
        ");
    }

    public function down(): void
    {
        // Sin vuelta atrás útil: el vínculo es correcto también con la lógica nueva.
    }
};
