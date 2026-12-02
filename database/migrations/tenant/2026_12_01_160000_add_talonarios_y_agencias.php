<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-26 Talonarios y agencias (modelo v14, secciones 6 y 14f).
 *
 * - Talonario: un rango de numeración de guías impreso en papel (`rango_numeracion.talonario`) que
 *   se entrega a una sucursal o agencia. La numeración automática nunca entrega un número de
 *   talonario (lo saltea), y un número de talonario solo lo usa la sucursal que lo recibió, mientras
 *   el talonario no esté anulado.
 * - Canales de guía nuevos: MOSTRADOR_MOVIL, TALONARIO, IMPORTACION y REGULARIZACION.
 * - Comisión de agencias (porcentaje y/o monto por guía, con vigencias que no se superponen): se paga
 *   solo por guías registradas en el sistema antes de despachar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rango_numeracion', function (Blueprint $table) {
            $table->boolean('talonario')->default(false);
            $table->string('entregado_a', 120)->nullable();
            $table->timestampTz('entregado_en')->nullable();
            $table->timestampTz('impreso_en')->nullable();
            $table->text('motivo_anulacion')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('CREATE INDEX rango_numeracion_talonario_idx ON rango_numeracion (desde, hasta) WHERE talonario');
        // Un talonario puede caer dentro de la banda automática (que lo saltea), pero no sobre otro talonario.
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT rango_numeracion_sin_superposicion');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_sin_superposicion EXCLUDE USING gist (tipo WITH =, talonario WITH =, int8range(desde, hasta, '[]') WITH &&)");

        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_canal_check');
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_canal_check CHECK (canal IN ('WEB', 'APP', 'CALLCENTER', 'MOSTRADOR', 'API', 'MOSTRADOR_MOVIL', 'TALONARIO', 'IMPORTACION', 'REGULARIZACION'))");

        // Un número de talonario solo lo usa la sucursal a la que se entregó, y no si está anulado.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_guia_valida_talonario() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE r record;
            BEGIN
              IF NEW.tipo <> 'COURRIER' THEN RETURN NEW; END IF;
              SELECT * INTO r FROM rango_numeracion
              WHERE tipo = 'GUIA' AND talonario AND NEW.numero BETWEEN desde AND hasta LIMIT 1;
              IF r.id IS NOT NULL THEN
                IF r.sucursal_id IS NOT NULL AND r.sucursal_id IS DISTINCT FROM NEW.sucursal_origen_id THEN
                  RAISE EXCEPTION 'La guía % pertenece al talonario de otra sucursal', NEW.numero USING ERRCODE = 'P0001';
                END IF;
                IF NOT r.activo THEN
                  RAISE EXCEPTION 'El talonario de la guía % está anulado', NEW.numero USING ERRCODE = 'P0001';
                END IF;
              ELSIF NEW.canal = 'TALONARIO' THEN
                RAISE EXCEPTION 'La guía % no pertenece a ningún talonario entregado', NEW.numero USING ERRCODE = 'P0001';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER tg_guia_valida_talonario BEFORE INSERT ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_valida_talonario();
            SQL);

        Schema::create('comision_agencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->decimal('porcentaje', 5, 2)->default(0);
            $table->decimal('monto_por_guia', 12, 2)->default(0);
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE comision_agencia
              ADD CONSTRAINT comision_agencia_porcentaje_check CHECK (porcentaje BETWEEN 0 AND 100),
              ADD CONSTRAINT comision_agencia_monto_check CHECK (monto_por_guia >= 0),
              ADD CONSTRAINT comision_agencia_vigencia_check CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde),
              ADD CONSTRAINT comision_agencia_sin_superposicion EXCLUDE USING gist
                (sucursal_id WITH =, daterange(vigente_desde, coalesce(vigente_hasta, 'infinity'::date), '[]') WITH &&)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('comision_agencia');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_guia_valida_talonario ON guia; DROP FUNCTION IF EXISTS fn_guia_valida_talonario()');
        DB::statement('ALTER TABLE guia DROP CONSTRAINT IF EXISTS guia_canal_check');
        DB::statement("ALTER TABLE guia ADD CONSTRAINT guia_canal_check CHECK (canal IN ('WEB', 'APP', 'CALLCENTER', 'MOSTRADOR', 'API'))");
        DB::statement('DROP INDEX IF EXISTS rango_numeracion_talonario_idx');
        DB::table('rango_numeracion')->where('talonario', true)->delete();
        DB::statement('ALTER TABLE rango_numeracion DROP CONSTRAINT rango_numeracion_sin_superposicion');
        DB::statement("ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_sin_superposicion EXCLUDE USING gist (tipo WITH =, int8range(desde, hasta, '[]') WITH &&)");
        Schema::table('rango_numeracion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['talonario', 'entregado_a', 'entregado_en', 'impreso_en', 'motivo_anulacion']);
        });
    }
};
