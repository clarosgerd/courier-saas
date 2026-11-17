<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cada BD de tenant es una base nueva — CreateDatabase (stancl/tenancy) no habilita
 * extensiones, asi que esto tiene que correr por cada tenant antes de cualquier
 * migracion que use columnas geography/geometry (ver create_shipments_table).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
    }

    public function down(): void
    {
        DB::statement('DROP EXTENSION IF EXISTS postgis');
    }
};
