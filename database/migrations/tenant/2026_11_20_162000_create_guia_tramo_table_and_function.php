<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 6 -- `guia_tramo` (red de hubs, sección 12b del .sql) con
 * `fn_plan_tramos()`: camino más rápido entre 2 sucursales sobre los
 * itinerarios activos (CTE recursivo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guia_tramo', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia')->cascadeOnDelete();
            $table->smallInteger('orden');
            $table->foreignId('sucursal_desde_id')->constrained('branches');
            $table->foreignId('sucursal_hasta_id')->constrained('branches');
            $table->foreignId('itinerario_id')->nullable()->constrained('itinerario')->nullOnDelete();
            $table->foreignId('despacho_id')->nullable()->constrained('despacho')->nullOnDelete();
            $table->enum('estado', ['PLANIFICADO', 'EN_CURSO', 'COMPLETADO', 'REPLANIFICADO', 'OMITIDO'])->default('PLANIFICADO');
            $table->timestampTz('eta_salida')->nullable();
            $table->timestampTz('eta_llegada')->nullable();
            $table->timestampTz('salida_real')->nullable();
            $table->timestampTz('llegada_real')->nullable();

            $table->unique(['guia_id', 'orden']);
        });
        DB::statement('ALTER TABLE guia_tramo ADD CONSTRAINT guia_tramo_orden_check CHECK (orden > 0)');
        DB::statement('ALTER TABLE guia_tramo ADD CONSTRAINT guia_tramo_distinto_check CHECK (sucursal_desde_id <> sucursal_hasta_id)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_plan_tramos(p_origen bigint, p_destino bigint, p_max_tramos int DEFAULT 4)
            RETURNS TABLE (orden int, sucursal_desde_id bigint, sucursal_hasta_id bigint, itinerario_id bigint, minutos int)
            LANGUAGE sql STABLE AS $$
              WITH RECURSIVE caminos AS (
                SELECT i.sucursal_destino_id AS nodo,
                       ARRAY[i.sucursal_origen_id, i.sucursal_destino_id] AS nodos,
                       ARRAY[i.id] AS itinerarios,
                       ARRAY[i.minutos_transito] AS tiempos,
                       i.minutos_transito AS total
                FROM itinerario i
                WHERE i.activo AND i.sucursal_origen_id = p_origen
                UNION ALL
                SELECT i.sucursal_destino_id,
                       c.nodos || i.sucursal_destino_id,
                       c.itinerarios || i.id,
                       c.tiempos || i.minutos_transito,
                       c.total + i.minutos_transito
                FROM caminos c
                JOIN itinerario i ON i.sucursal_origen_id = c.nodo AND i.activo
                WHERE c.nodo <> p_destino
                  AND NOT i.sucursal_destino_id = ANY (c.nodos)
                  AND cardinality(c.itinerarios) < p_max_tramos
              ),
              mejor AS (
                SELECT * FROM caminos WHERE nodo = p_destino ORDER BY total, cardinality(itinerarios) LIMIT 1
              )
              SELECT g.n::int, m.nodos[g.n], m.nodos[g.n + 1], m.itinerarios[g.n], m.tiempos[g.n]
              FROM mejor m, generate_series(1, cardinality(m.itinerarios)) AS g(n)
              ORDER BY g.n
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fn_plan_tramos');
        Schema::dropIfExists('guia_tramo');
    }
};
