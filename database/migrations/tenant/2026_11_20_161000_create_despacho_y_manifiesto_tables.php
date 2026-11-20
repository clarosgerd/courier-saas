<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 6 -- `despacho`+`manifiesto`+`manifiesto_item`+`despacho_manifiesto`
 * (sección 12 del .sql), con `fn_recepcion_teorica()`/`fn_recepcion_fisica_cerrar()`
 * reales de Postgres. Un manifiesto agrupa piezas/contenedores hacia un
 * DESTINO FINAL y puede viajar por varios despachos (transbordo) -- más rico
 * que el `Manifest`/`manifests` ya construido (T19), que sigue siendo el
 * activo hoy (`ManifestController`, etc.): este esquema queda listo y
 * probado para cuando StageLOG necesite consolidación/transbordo real, sin
 * cortar lo que ya funciona (mismo criterio que `guia_seguro` en la fase 3 o
 * `fn_confirmar_preguia` en la fase 5 -- esquema y función primero, el
 * cutover de la aplicación es una decisión aparte).
 *
 * `despacho.vuelo_id` queda sin FK (StageAIR, fase 10, no existe todavía).
 * `usuario_id` del .sql -> `user_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('despacho', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero');
            $table->foreignId('transportista_id')->constrained('transportista');
            $table->foreignId('itinerario_id')->nullable()->constrained('itinerario')->nullOnDelete();
            $table->unsignedBigInteger('vuelo_id')->nullable(); // FK en fase 10 (StageAIR, vuelo)
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculo')->nullOnDelete();
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->string('guia_transportista', 40)->nullable();
            $table->timestampTz('salida_en');
            $table->timestampTz('llegada_estimada')->nullable();
            $table->decimal('costo', 12, 2)->default(0);
            $table->string('descripcion', 200)->nullable();
            $table->enum('estado', ['ABIERTO', 'EN_TRANSITO', 'ARRIBADO', 'RECIBIDO', 'CON_DIFERENCIAS', 'CANCELADO'])->default('ABIERTO');
            $table->timestampTz('recepcion_teorica_en')->nullable();
            $table->foreignId('recepcion_teorica_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recepcion_fisica_en')->nullable();
            $table->foreignId('recepcion_fisica_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->unique('numero');
        });

        Schema::create('manifiesto', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('numero');
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->enum('estado', ['ABIERTO', 'EMITIDO', 'EN_TRANSITO', 'EN_TRANSBORDO', 'RECIBIDO', 'CON_DIFERENCIAS', 'CERRADO'])->default('ABIERTO');
            $table->timestampTz('emitido_en')->nullable();
            $table->foreignId('emitido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entregado_a', 150)->nullable();
            $table->string('firma_url')->nullable();
            $table->timestampTz('recibido_en')->nullable();
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notas')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique('numero');
        });

        Schema::create('despacho_manifiesto', function (Blueprint $table) {
            $table->foreignId('despacho_id')->constrained('despacho');
            $table->foreignId('manifiesto_id')->constrained('manifiesto');
            $table->smallInteger('orden')->default(1);

            $table->primary(['despacho_id', 'manifiesto_id']);
        });

        Schema::create('manifiesto_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('manifiesto_id')->constrained('manifiesto')->cascadeOnDelete();
            $table->foreignId('contenedor_id')->nullable()->constrained('contenedor')->nullOnDelete();
            $table->foreignUuid('pieza_id')->nullable()->constrained('pieza')->nullOnDelete();
            $table->enum('estado', ['CARGADO', 'RECIBIDO_TEORICO', 'RECIBIDO', 'FALTANTE', 'SOBRANTE', 'DANADO'])->default('CARGADO');
            $table->timestampTz('recibido_teorico_en')->nullable();
            $table->timestampTz('recibido_fisico_en')->nullable();
            $table->foreignId('recibido_fisico_por')->nullable()->constrained('users')->nullOnDelete();

            $table->index('manifiesto_id');
        });
        DB::statement('ALTER TABLE manifiesto_item ADD CONSTRAINT manifiesto_item_contenedor_o_pieza_check CHECK (num_nonnulls(contenedor_id, pieza_id) = 1)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_recepcion_teorica(p_numero_despacho bigint, p_usuario bigint)
            RETURNS integer LANGUAGE plpgsql AS $$
            DECLARE d record; n integer;
            BEGIN
              SELECT * INTO d FROM despacho WHERE numero = p_numero_despacho;
              IF d IS NULL THEN RAISE EXCEPTION 'No existe el despacho %', p_numero_despacho; END IF;
              IF d.recepcion_teorica_en IS NOT NULL THEN RAISE EXCEPTION 'El despacho % ya fue recibido', p_numero_despacho; END IF;

              UPDATE manifiesto_item mi SET estado = 'RECIBIDO_TEORICO', recibido_teorico_en = now()
              FROM despacho_manifiesto dm
              WHERE dm.despacho_id = d.id AND mi.manifiesto_id = dm.manifiesto_id AND mi.estado = 'CARGADO';
              GET DIAGNOSTICS n = ROW_COUNT;

              UPDATE manifiesto m
                 SET estado = CASE WHEN m.sucursal_destino_id = d.sucursal_destino_id THEN 'RECIBIDO' ELSE 'EN_TRANSBORDO' END,
                     recibido_en = now(), recibido_por = p_usuario
              FROM despacho_manifiesto dm WHERE dm.despacho_id = d.id AND m.id = dm.manifiesto_id;

              UPDATE despacho SET estado = 'RECIBIDO', recepcion_teorica_en = now(), recepcion_teorica_por = p_usuario
              WHERE id = d.id;
              RETURN n;
            END $$;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_recepcion_fisica_cerrar(p_numero_despacho bigint, p_usuario bigint)
            RETURNS integer LANGUAGE plpgsql AS $$
            DECLARE d record; n integer;
            BEGIN
              SELECT * INTO d FROM despacho WHERE numero = p_numero_despacho;
              UPDATE manifiesto_item mi SET estado = 'FALTANTE'
              FROM despacho_manifiesto dm
              WHERE dm.despacho_id = d.id AND mi.manifiesto_id = dm.manifiesto_id
                AND mi.recibido_fisico_en IS NULL AND mi.estado IN ('CARGADO','RECIBIDO_TEORICO');
              GET DIAGNOSTICS n = ROW_COUNT;
              UPDATE despacho SET recepcion_fisica_en = now(), recepcion_fisica_por = p_usuario,
                     estado = CASE WHEN n > 0 THEN 'CON_DIFERENCIAS' ELSE 'RECIBIDO' END
              WHERE id = d.id;
              IF n > 0 THEN
                UPDATE manifiesto m SET estado = 'CON_DIFERENCIAS'
                FROM despacho_manifiesto dm
                WHERE dm.despacho_id = d.id AND m.id = dm.manifiesto_id
                  AND EXISTS (SELECT 1 FROM manifiesto_item x WHERE x.manifiesto_id = m.id AND x.estado = 'FALTANTE');
              END IF;
              RETURN n;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fn_recepcion_fisica_cerrar');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_recepcion_teorica');
        Schema::dropIfExists('manifiesto_item');
        Schema::dropIfExists('despacho_manifiesto');
        Schema::dropIfExists('manifiesto');
        Schema::dropIfExists('despacho');
    }
};
