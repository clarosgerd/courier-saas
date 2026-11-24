<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * StageADMIN · ADM-18 -- con rangos administrables a mano, dos rangos del mismo tipo no pueden
 * superponerse: `guia(tipo, numero)`, `manifiesto.numero` y `despacho.numero` son únicos, y dos
 * bandas superpuestas terminarían entregando el mismo número dos veces. Mismo mecanismo que
 * `recargo_vigencia` (btree_gist ya está habilitado).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_sin_superposicion
            EXCLUDE USING gist (tipo WITH =, int8range(desde, hasta, '[]') WITH &&)
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT rango_numeracion_sin_superposicion');
    }
};
