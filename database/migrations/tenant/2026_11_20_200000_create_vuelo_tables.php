<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 10 (StageAIR, F3 del documento guía) -- `vuelo`+`vuelo_reserva`
 * (sección 11b del .sql) con `fn_valida_seguridad_vuelo()` real: una guía
 * aérea solo se confirma/embarca en un vuelo si tiene `inspeccion_seguridad`
 * aprobada o el cliente es "expedidor conocido" vigente
 * (`cliente.expedidor_conocido`/`expedidor_conocido_vence`, ya existentes
 * desde la fase 1). Cierra el FK diferido `despacho.vuelo_id` (abierto
 * desde la fase 6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vuelo', function (Blueprint $table) {
            $table->id();
            $table->string('numero_vuelo', 10);
            $table->date('fecha');
            $table->foreignId('origen_id')->constrained('branches');
            $table->foreignId('destino_id')->constrained('branches');
            $table->timestampTz('salida_prog');
            $table->timestampTz('llegada_prog');
            $table->timestampTz('salida_real')->nullable();
            $table->timestampTz('llegada_real')->nullable();
            $table->string('matricula', 10)->nullable();
            $table->decimal('capacidad_kg', 10, 2);
            $table->decimal('capacidad_m3', 8, 3)->nullable();
            $table->timestampTz('cierre_carga')->nullable();
            $table->enum('estado', ['PROGRAMADO', 'CERRADO', 'DESPEGADO', 'ARRIBADO', 'CANCELADO'])->default('PROGRAMADO');

            $table->unique(['numero_vuelo', 'fecha']);
        });

        Schema::create('vuelo_reserva', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vuelo_id')->constrained('vuelo');
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->smallInteger('piezas');
            $table->decimal('peso_kg', 10, 2);
            $table->decimal('volumen_m3', 8, 3)->nullable();
            $table->enum('estado', ['RESERVADA', 'CONFIRMADA', 'EMBARCADA', 'DESCARGADA', 'CANCELADA'])->default('RESERVADA');

            $table->unique(['vuelo_id', 'guia_id']);
        });

        Schema::create('inspeccion_seguridad', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignId('contenedor_id')->nullable()->constrained('contenedor')->nullOnDelete();
            $table->enum('metodo', ['RAYOS_X', 'MANUAL', 'TRAZAS', 'CANINO']);
            $table->enum('resultado', ['APROBADA', 'RECHAZADA', 'REQUIERE_APERTURA']);
            $table->foreignId('inspector_id')->constrained('users');
            $table->text('observaciones')->nullable();
            $table->timestampTz('inspeccionada_en')->useCurrent();
        });
        DB::statement('ALTER TABLE inspeccion_seguridad ADD CONSTRAINT inspeccion_seguridad_guia_o_contenedor_check CHECK (num_nonnulls(guia_id, contenedor_id) = 1)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_valida_seguridad_vuelo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE v_ok boolean;
            BEGIN
              SELECT EXISTS (SELECT 1 FROM inspeccion_seguridad i
                             WHERE i.guia_id = NEW.guia_id AND i.resultado = 'APROBADA')
                  OR EXISTS (SELECT 1 FROM guia g JOIN cliente c ON c.id = g.cliente_id
                             WHERE g.id = NEW.guia_id AND c.expedidor_conocido
                               AND (c.expedidor_conocido_vence IS NULL OR c.expedidor_conocido_vence >= current_date))
                INTO v_ok;
              IF NOT v_ok AND NEW.estado IN ('CONFIRMADA','EMBARCADA') THEN
                RAISE EXCEPTION 'La guía no tiene inspección de seguridad aprobada';
              END IF;
              RETURN NEW;
            END $$;
        SQL);
        DB::unprepared('CREATE TRIGGER tg_valida_seguridad_vuelo BEFORE INSERT OR UPDATE OF estado ON vuelo_reserva FOR EACH ROW EXECUTE FUNCTION fn_valida_seguridad_vuelo()');

        // Cierra el FK diferido desde la fase 6 (despacho.vuelo_id quedó sin
        // constraint porque `vuelo` todavía no existía).
        Schema::table('despacho', function (Blueprint $table) {
            $table->foreign('vuelo_id')->references('id')->on('vuelo')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('despacho', function (Blueprint $table) {
            $table->dropForeign(['vuelo_id']);
        });
        DB::unprepared('DROP TRIGGER IF EXISTS tg_valida_seguridad_vuelo ON vuelo_reserva');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_valida_seguridad_vuelo');
        Schema::dropIfExists('inspeccion_seguridad');
        Schema::dropIfExists('vuelo_reserva');
        Schema::dropIfExists('vuelo');
    }
};
