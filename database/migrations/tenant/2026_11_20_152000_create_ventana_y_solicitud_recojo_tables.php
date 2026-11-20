<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5 -- `ventana_recojo`+`solicitud_recojo`+`solicitud_recojo_guia`
 * (sección 10 del .sql). `dias_semana` es `smallint[]` -- el schema builder
 * de Laravel no tiene un tipo "array" para Postgres, se agrega con SQL
 * crudo después de crear el resto de la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ventana_recojo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignId('direccion_id')->nullable()->constrained('direccion')->nullOnDelete();
            $table->enum('tipo', ['FIJO', 'A_DEMANDA']);
            $table->time('hora_desde');
            $table->time('hora_hasta');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('vigente_desde')->default(now());
            $table->date('vigente_hasta')->nullable();
            $table->boolean('activa')->default(true);
            $table->foreignId('asignada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE ventana_recojo ADD COLUMN dias_semana smallint[] NOT NULL');
        DB::statement('ALTER TABLE ventana_recojo ADD CONSTRAINT ventana_recojo_dias_check CHECK (dias_semana <@ ARRAY[1,2,3,4,5,6,7]::smallint[])');
        DB::statement("ALTER TABLE ventana_recojo ADD CONSTRAINT ventana_recojo_hora_check CHECK (hora_hasta >= hora_desde + interval '30 minutes')");
        DB::statement("ALTER TABLE ventana_recojo ADD CONSTRAINT ventana_recojo_fijo_direccion_check CHECK (tipo <> 'FIJO' OR direccion_id IS NOT NULL)");
        DB::statement('CREATE INDEX ventana_recojo_cliente_idx ON ventana_recojo (cliente_id) WHERE activa');

        Schema::create('solicitud_recojo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente');
            $table->foreignId('direccion_id')->constrained('direccion');
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->timestampTz('ventana_desde');
            $table->timestampTz('ventana_hasta');
            $table->smallInteger('piezas_estimadas')->nullable();
            $table->text('observaciones')->nullable();
            $table->enum('origen', ['CLIENTE', 'PROGRAMADO', 'CALLCENTER', 'MENSAJERO'])->default('CLIENTE');
            $table->foreignId('ventana_recojo_id')->nullable()->constrained('ventana_recojo')->nullOnDelete();
            $table->foreignId('fuera_ventana_autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('estado', ['PUBLICADA', 'ACEPTADA', 'ASIGNADA', 'EN_CURSO', 'RECOGIDA', 'FALLIDA', 'CANCELADA'])->default('PUBLICADA');
            $table->timestampTz('publicada_en')->useCurrent();
            $table->foreignId('aceptada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('aceptada_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::statement('ALTER TABLE solicitud_recojo ADD CONSTRAINT solicitud_recojo_ventana_check CHECK (ventana_hasta > ventana_desde)');
        DB::statement('CREATE INDEX solicitud_recojo_bolsa_idx ON solicitud_recojo (sucursal_id, estado)');

        Schema::create('solicitud_recojo_guia', function (Blueprint $table) {
            $table->foreignId('solicitud_id')->constrained('solicitud_recojo')->cascadeOnDelete();
            $table->foreignUuid('guia_id')->constrained('guia');

            $table->primary(['solicitud_id', 'guia_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_valida_ventana_recojo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
              v_desde timestamp := NEW.ventana_desde AT TIME ZONE 'America/La_Paz';
              v_hasta timestamp := NEW.ventana_hasta AT TIME ZONE 'America/La_Paz';
              v_id    bigint;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM direccion d WHERE d.id = NEW.direccion_id AND d.sirve_recojo AND d.deleted_at IS NULL) THEN
                RAISE EXCEPTION 'La dirección elegida no está habilitada para recojos';
              END IF;
              IF NEW.fuera_ventana_autorizado_por IS NOT NULL THEN
                RETURN NEW;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM ventana_recojo w
                             WHERE w.cliente_id = NEW.cliente_id AND w.activa
                               AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)) THEN
                RETURN NEW;
              END IF;
              SELECT w.id INTO v_id
              FROM ventana_recojo w
              WHERE w.cliente_id = NEW.cliente_id AND w.activa
                AND (w.direccion_id IS NULL OR w.direccion_id = NEW.direccion_id)
                AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
                AND extract(isodow FROM v_desde)::smallint = ANY (w.dias_semana)
                AND v_desde::date = v_hasta::date
                AND v_desde::time >= w.hora_desde AND v_hasta::time <= w.hora_hasta
              ORDER BY w.direccion_id NULLS LAST
              LIMIT 1;
              IF v_id IS NULL THEN
                RAISE EXCEPTION 'El horario pedido está fuera de las ventanas de recojo asignadas al cliente';
              END IF;
              NEW.ventana_recojo_id := v_id;
              RETURN NEW;
            END $$;

            CREATE TRIGGER tg_valida_ventana_recojo BEFORE INSERT OR UPDATE OF ventana_desde, ventana_hasta, direccion_id
              ON solicitud_recojo FOR EACH ROW EXECUTE FUNCTION fn_valida_ventana_recojo();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_generar_recojos_programados(p_fecha date) RETURNS integer
            LANGUAGE plpgsql AS $$
            DECLARE n integer;
            BEGIN
              INSERT INTO solicitud_recojo (cliente_id, direccion_id, sucursal_id, ventana_desde, ventana_hasta,
                                            origen, ventana_recojo_id, aceptada_por, estado)
              SELECT w.cliente_id, w.direccion_id,
                     coalesce(
                       (SELECT b.id FROM branches b WHERE b.ciudad_id = d.ciudad_id ORDER BY b.tipo = 'OFICINA' DESC LIMIT 1),
                       (SELECT b.id FROM branches b ORDER BY b.id LIMIT 1)
                     ),
                     (p_fecha + w.hora_desde) AT TIME ZONE 'America/La_Paz',
                     (p_fecha + w.hora_hasta) AT TIME ZONE 'America/La_Paz',
                     'PROGRAMADO', w.id, w.user_id,
                     CASE WHEN w.user_id IS NULL THEN 'PUBLICADA' ELSE 'ASIGNADA' END
              FROM ventana_recojo w
              JOIN direccion d ON d.id = w.direccion_id
              WHERE w.tipo = 'FIJO' AND w.activa AND d.deleted_at IS NULL
                AND p_fecha BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
                AND extract(isodow FROM p_fecha)::smallint = ANY (w.dias_semana)
                AND NOT EXISTS (SELECT 1 FROM solicitud_recojo r
                                WHERE r.ventana_recojo_id = w.id
                                  AND (r.ventana_desde AT TIME ZONE 'America/La_Paz')::date = p_fecha);
              GET DIAGNOSTICS n = ROW_COUNT;
              RETURN n;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fn_generar_recojos_programados');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_valida_ventana_recojo ON solicitud_recojo');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_valida_ventana_recojo');
        Schema::dropIfExists('solicitud_recojo_guia');
        Schema::dropIfExists('solicitud_recojo');
        Schema::dropIfExists('ventana_recojo');
    }
};
