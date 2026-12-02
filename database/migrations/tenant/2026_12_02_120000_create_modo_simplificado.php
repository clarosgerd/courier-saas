<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modo simplificado de operación (sección 6.20, v14): los controles mínimos de las sucursales que no
 * escanean ni imprimen.
 *
 * - `conteo_bultos`: cuántos bultos se entregan al transportista (SALIDA) o se reciben (LLEGADA) en
 *   cada despacho, frente a lo esperado; la diferencia queda como excepción CONTEO_DIFERENCIA.
 * - `muestra_recepcion`: piezas elegidas al azar al recibir (por defecto 10 %, mínimo 3), verificadas
 *   escribiendo sus últimos dígitos; si falta alguna, MUESTRA_FALLIDA y recepción física.
 * - `despacho.recepcion_modo`: TEORICA, ALEATORIA o FISICA.
 * - El escalamiento (más de N diferencias en 30 días) pone `branches.recepcion_fisica_hasta`; mientras
 *   dure, la base rechaza la recepción teórica (`fn_recepcion_teorica` con modo distinto de FISICA).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conteo_bultos', function (Blueprint $table) {
            $table->id();
            $table->string('traspaso', 12);
            $table->unsignedBigInteger('referencia_id');
            $table->string('momento', 8);
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->integer('esperado');
            $table->integer('contado');
            $table->foreignId('contado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('contado_en')->useCurrent();
            $table->unique(['traspaso', 'referencia_id', 'momento']);
        });
        DB::statement('ALTER TABLE conteo_bultos ADD COLUMN diferencia integer GENERATED ALWAYS AS (contado - esperado) STORED');
        DB::statement("ALTER TABLE conteo_bultos ADD CONSTRAINT conteo_bultos_traspaso_check CHECK (traspaso IN ('DESPACHO', 'MINIDESPACHO')),
            ADD CONSTRAINT conteo_bultos_momento_check CHECK (momento IN ('SALIDA', 'LLEGADA')),
            ADD CONSTRAINT conteo_bultos_contado_check CHECK (contado >= 0)");

        Schema::create('muestra_recepcion', function (Blueprint $table) {
            $table->foreignId('despacho_id')->constrained('despacho')->cascadeOnDelete();
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->timestampTz('verificada_en')->nullable();
            $table->foreignId('verificada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->primary(['despacho_id', 'pieza_id']);
        });

        Schema::table('despacho', function (Blueprint $table) {
            $table->string('recepcion_modo', 9)->nullable();
            $table->string('muestra_resultado', 16)->nullable();
        });
        DB::statement("ALTER TABLE despacho ADD CONSTRAINT despacho_recepcion_modo_check CHECK (recepcion_modo IS NULL OR recepcion_modo IN ('TEORICA', 'ALEATORIA', 'FISICA')),
            ADD CONSTRAINT despacho_muestra_resultado_check CHECK (muestra_resultado IS NULL OR muestra_resultado IN ('MUESTRA_CORRECTA', 'PASAR_A_FISICA'))");

        // La recepción teórica o aleatoria queda bloqueada mientras la sucursal esté en física obligatoria.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_despacho_recepcion_permitida() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE v_hasta date;
            BEGIN
              IF NEW.recepcion_modo IS NOT NULL AND NEW.recepcion_modo <> 'FISICA'
                 AND NEW.recepcion_modo IS DISTINCT FROM OLD.recepcion_modo THEN
                SELECT recepcion_fisica_hasta INTO v_hasta FROM branches WHERE id = NEW.sucursal_destino_id;
                IF v_hasta IS NOT NULL AND v_hasta >= (now() AT TIME ZONE 'America/La_Paz')::date THEN
                  RAISE EXCEPTION 'Por diferencias recientes, esta sucursal debe recibir en forma física (uno a uno) hasta el %', to_char(v_hasta, 'DD/MM/YYYY');
                END IF;
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER trg_despacho_recepcion_permitida BEFORE UPDATE OF recepcion_modo ON despacho
              FOR EACH ROW EXECUTE FUNCTION fn_despacho_recepcion_permitida();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_despacho_recepcion_permitida ON despacho; DROP FUNCTION IF EXISTS fn_despacho_recepcion_permitida()');
        Schema::table('despacho', fn (Blueprint $table) => $table->dropColumn(['recepcion_modo', 'muestra_resultado']));
        Schema::dropIfExists('muestra_recepcion');
        Schema::dropIfExists('conteo_bultos');
    }
};
