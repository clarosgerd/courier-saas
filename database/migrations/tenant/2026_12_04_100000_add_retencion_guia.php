<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LOG-17 "Retener": una guía observada queda retenida en origen hasta que alguien la libera. Mientras
 * tanto la base no deja consolidarla, manifestarla, ponerla en un minidespacho ni moverla a un estado
 * de viaje o de entrega (sí devolverla al remitente o anularla).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guia', function (Blueprint $table) {
            $table->timestampTz('retenida_en')->nullable();
            $table->string('retenida_motivo', 300)->nullable();
            $table->foreignId('retenida_por')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('CREATE INDEX ix_guia_retenida ON guia (sucursal_origen_id) WHERE retenida_en IS NOT NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_bloquear_guia_retenida() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE v_numero bigint;
            BEGIN
              IF NEW.pieza_id IS NOT NULL THEN
                SELECT g.numero INTO v_numero FROM pieza p JOIN guia g ON g.id = p.guia_id
                WHERE p.id = NEW.pieza_id AND g.retenida_en IS NOT NULL;
                IF v_numero IS NOT NULL THEN
                  RAISE EXCEPTION 'La guía % está retenida (envío observado): libérala en LOG-17 antes de despacharla', v_numero USING ERRCODE = 'P0001';
                END IF;
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER tg_contenedor_sin_retenida BEFORE INSERT ON contenedor_pieza FOR EACH ROW EXECUTE FUNCTION fn_bloquear_guia_retenida();
            CREATE TRIGGER tg_manifiesto_sin_retenida BEFORE INSERT ON manifiesto_item FOR EACH ROW EXECUTE FUNCTION fn_bloquear_guia_retenida();
            CREATE TRIGGER tg_minidespacho_sin_retenida BEFORE INSERT ON minidespacho_item FOR EACH ROW EXECUTE FUNCTION fn_bloquear_guia_retenida();

            CREATE OR REPLACE FUNCTION fn_guia_retenida_no_viaja() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.retenida_en IS NOT NULL AND NEW.estado IS DISTINCT FROM OLD.estado
                 AND NEW.estado IN ('DES', 'HUB', 'ARR', 'ALD', 'RUT', 'ENT', 'NEN') THEN
                RAISE EXCEPTION 'La guía % está retenida (envío observado): libérala en LOG-17 antes de moverla', NEW.numero USING ERRCODE = 'P0001';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER tg_guia_retenida_no_viaja BEFORE UPDATE OF estado ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_retenida_no_viaja();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS tg_guia_retenida_no_viaja ON guia;
            DROP FUNCTION IF EXISTS fn_guia_retenida_no_viaja();
            DROP TRIGGER IF EXISTS tg_contenedor_sin_retenida ON contenedor_pieza;
            DROP TRIGGER IF EXISTS tg_manifiesto_sin_retenida ON manifiesto_item;
            DROP TRIGGER IF EXISTS tg_minidespacho_sin_retenida ON minidespacho_item;
            DROP FUNCTION IF EXISTS fn_bloquear_guia_retenida();
        SQL);
        DB::statement('DROP INDEX IF EXISTS ix_guia_retenida');
        Schema::table('guia', fn (Blueprint $table) => $table->dropConstrainedForeignId('retenida_por'));
        Schema::table('guia', fn (Blueprint $table) => $table->dropColumn(['retenida_en', 'retenida_motivo']));
    }
};
