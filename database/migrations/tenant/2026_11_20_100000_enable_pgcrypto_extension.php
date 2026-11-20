<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fase 2 (guía y pieza) -- a diferencia de los catálogos/cliente de la fase 1
 * (bigint, sin necesidad real de generación offline), `guia`/`pieza`/
 * `evento_tracking` SÍ tienen un requisito real y documentado (sección 6.1 y
 * 9.2 de "STAGE-CARGO — Documento Guía del Proyecto"): sus PK deben poder
 * generarse en el celular del mensajero sin conexión, así que van como UUID
 * (igual que el .sql original), no bigint. gen_random_uuid() necesita
 * pgcrypto -- lo mismo que ya hace enable_postgis_extension.php por tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');
    }

    public function down(): void
    {
        DB::statement('DROP EXTENSION IF EXISTS pgcrypto');
    }
};
