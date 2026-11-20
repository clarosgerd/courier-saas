<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 3 (tarifas) -- `recargo_vigencia` necesita un EXCLUDE USING gist para
 * que 2 vigencias del mismo recargo no se puedan superponer en el tiempo
 * (sección 6.3 del .sql); btree_gist es lo que permite combinar una columna
 * normal (recargo_id) con un rango (daterange) en ese mismo índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
    }

    public function down(): void
    {
        DB::statement('DROP EXTENSION IF EXISTS btree_gist');
    }
};
