<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4 -- `inventario`+`inventario_item` (sección 11 del .sql) con sus 2
 * funciones reales de Postgres: `fn_inventario_abrir()` (carga las piezas que
 * se esperan encontrar) y `fn_inventario_leer()` (registra una lectura
 * durante el conteo). `usuario_id` del .sql (RBAC propio no migrado, ver
 * fase 1) se reemplaza por `user_id` (`users`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('almacen_id')->constrained('almacen');
            $table->foreignId('zona_id')->nullable()->constrained('zona_almacen')->nullOnDelete();
            $table->foreignId('ubicacion_id')->nullable()->constrained('ubicacion_almacen')->nullOnDelete();
            $table->enum('tipo', ['TOTAL', 'PARCIAL', 'CICLICO'])->default('TOTAL');
            $table->enum('estado', ['ABIERTO', 'CERRADO', 'ANULADO'])->default('ABIERTO');
            $table->foreignId('iniciado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('iniciado_en')->useCurrent();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cerrado_en')->nullable();
            $table->text('observaciones')->nullable();
        });

        Schema::create('inventario_item', function (Blueprint $table) {
            $table->foreignId('inventario_id')->constrained('inventario')->cascadeOnDelete();
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->boolean('esperado')->default(false);
            $table->boolean('encontrado')->default(false);
            $table->foreignId('ubicacion_esperada_id')->nullable()->constrained('ubicacion_almacen')->nullOnDelete();
            $table->foreignId('ubicacion_encontrada_id')->nullable()->constrained('ubicacion_almacen')->nullOnDelete();
            $table->timestampTz('leido_en')->nullable();

            $table->primary(['inventario_id', 'pieza_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE inventario_item ADD COLUMN resultado VARCHAR(12) GENERATED ALWAYS AS (
              CASE WHEN esperado AND encontrado AND ubicacion_encontrada_id IS DISTINCT FROM ubicacion_esperada_id THEN 'MAL_UBICADA'
                   WHEN esperado AND encontrado THEN 'OK'
                   WHEN esperado THEN 'FALTANTE'
                   ELSE 'SOBRANTE' END) STORED
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_inventario_abrir(p_inventario bigint) RETURNS integer
            LANGUAGE plpgsql AS $$
            DECLARE i record; n integer;
            BEGIN
              SELECT * INTO i FROM inventario WHERE id = p_inventario AND estado = 'ABIERTO';
              IF i IS NULL THEN RAISE EXCEPTION 'Inventario inexistente o cerrado'; END IF;
              INSERT INTO inventario_item (inventario_id, pieza_id, esperado, ubicacion_esperada_id)
              SELECT i.id, p.id, true, p.ubicacion_id
              FROM pieza p JOIN ubicacion_almacen u ON u.id = p.ubicacion_id
              WHERE u.almacen_id = i.almacen_id
                AND (i.zona_id IS NULL OR u.zona_id = i.zona_id)
                AND (i.ubicacion_id IS NULL OR u.id = i.ubicacion_id)
                AND p.estado NOT IN ('ENT', 'ANU', 'RUT', 'DES', 'DEV')
              ON CONFLICT DO NOTHING;
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END $$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_inventario_leer(p_inventario bigint, p_codigo text, p_ubicacion bigint) RETURNS text
            LANGUAGE plpgsql AS $$
            DECLARE v_pieza_id uuid;
            BEGIN
              SELECT p.id INTO v_pieza_id FROM pieza p WHERE p.codigo = p_codigo;
              IF v_pieza_id IS NULL THEN RETURN 'DESCONOCIDA'; END IF;
              INSERT INTO inventario_item (inventario_id, pieza_id, encontrado, ubicacion_encontrada_id, leido_en)
              VALUES (p_inventario, v_pieza_id, true, p_ubicacion, now())
              ON CONFLICT (inventario_id, pieza_id) DO UPDATE
                SET encontrado = true, ubicacion_encontrada_id = EXCLUDED.ubicacion_encontrada_id, leido_en = now();
              RETURN (SELECT resultado FROM inventario_item WHERE inventario_id = p_inventario AND pieza_id = v_pieza_id);
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fn_inventario_leer');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_inventario_abrir');
        Schema::dropIfExists('inventario_item');
        Schema::dropIfExists('inventario');
    }
};
