<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zonas de reparto (modelo v5: "polígonos de reparto: cada dirección se asigna a una zona
 * automáticamente"). Las columnas que las esperaban ya existían sin FK: `direccion.zona_reparto_id`
 * y `guia.zona_entrega_id`.
 *
 * - `fn_zona_de_punto(geography)`: la zona ACTIVA que cubre el punto; si se superponen, la de menor
 *   área (la más específica).
 * - Triggers: al guardar el punto de una dirección, o el punto/dirección de entrega de una guía, se
 *   completa su zona sola. Al cambiar una zona, StageADMIN recalcula las direcciones afectadas.
 * - `user_zona`: zonas habituales del personal (ADM-05; personal = users).
 * - `es_extendida`: habilita el recargo con condición "zona extendida" (ADM-09).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zona_reparto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->string('codigo', 10)->unique();
            $table->string('nombre', 80);
            $table->geography('area', subtype: 'multipolygon', srid: 4326);
            $table->boolean('es_extendida')->default(false);
            $table->boolean('activa')->default(true);
            $table->timestamps();
        });
        DB::statement('CREATE INDEX zona_reparto_area_idx ON zona_reparto USING gist (area)');

        Schema::table('direccion', fn (Blueprint $table) => $table->foreign('zona_reparto_id')->references('id')->on('zona_reparto')->nullOnDelete());
        Schema::table('guia', fn (Blueprint $table) => $table->foreign('zona_entrega_id')->references('id')->on('zona_reparto')->nullOnDelete());

        Schema::create('user_zona', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('zona_id')->constrained('zona_reparto')->cascadeOnDelete();
            $table->primary(['user_id', 'zona_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_zona_de_punto(p geography) RETURNS bigint
            LANGUAGE sql STABLE AS $$
                SELECT id FROM zona_reparto
                WHERE p IS NOT NULL AND activa AND ST_Covers(area, p)
                ORDER BY ST_Area(area) LIMIT 1
            $$;

            CREATE OR REPLACE FUNCTION fn_direccion_zona() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.zona_reparto_id := fn_zona_de_punto(NEW.punto);
                RETURN NEW;
            END $$;

            CREATE TRIGGER tg_direccion_zona BEFORE INSERT OR UPDATE OF punto ON direccion
                FOR EACH ROW EXECUTE FUNCTION fn_direccion_zona();

            CREATE OR REPLACE FUNCTION fn_guia_zona() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.zona_entrega_id := coalesce(
                    fn_zona_de_punto(NEW.punto_entrega),
                    (SELECT zona_reparto_id FROM direccion WHERE id = NEW.direccion_entrega_id)
                );
                RETURN NEW;
            END $$;

            CREATE TRIGGER tg_guia_zona BEFORE INSERT OR UPDATE OF punto_entrega, direccion_entrega_id ON guia
                FOR EACH ROW EXECUTE FUNCTION fn_guia_zona();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS tg_guia_zona ON guia;
            DROP FUNCTION IF EXISTS fn_guia_zona();
            DROP TRIGGER IF EXISTS tg_direccion_zona ON direccion;
            DROP FUNCTION IF EXISTS fn_direccion_zona();
            DROP FUNCTION IF EXISTS fn_zona_de_punto(geography);
        SQL);
        Schema::dropIfExists('user_zona');
        Schema::table('guia', fn (Blueprint $table) => $table->dropForeign(['zona_entrega_id']));
        Schema::table('direccion', fn (Blueprint $table) => $table->dropForeign(['zona_reparto_id']));
        Schema::dropIfExists('zona_reparto');
    }
};
