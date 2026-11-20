<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fase 5 -- `acta_vehiculo`+`intento_entrega`+`calificacion` (sección 10 del .sql). Cierra el FK de `lectura.acta_id` diferido en la fase 4. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acta_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->enum('tipo', ['CARGA', 'DESCARGA']);
            $table->foreignId('jornada_id')->constrained('jornada');
            $table->foreignId('ruta_id')->nullable()->constrained('ruta')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('operador_id')->nullable()->constrained('users')->nullOnDelete();
            $table->integer('piezas_esperadas')->default(0);
            $table->integer('piezas_leidas')->default(0);
            $table->jsonb('faltantes')->nullable();
            $table->text('observaciones')->nullable();
            $table->enum('estado', ['ABIERTA', 'CERRADA', 'CON_DIFERENCIA'])->default('ABIERTA');
            $table->timestampTz('confirmado_mensajero_en')->nullable();
            $table->timestampTz('confirmado_operador_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('lectura', function (Blueprint $table) {
            $table->foreign('acta_id')->references('id')->on('acta_vehiculo')->nullOnDelete();
        });

        Schema::create('intento_entrega', function (Blueprint $table) {
            $table->id();
            $table->enum('modo', ['DOMICILIO', 'VENTANILLA'])->default('DOMICILIO');
            $table->foreignId('tarea_id')->nullable()->constrained('tarea')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('atendido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->enum('resultado', ['ENTREGADO', 'PARCIAL', 'FALLIDO']);
            $table->text('observaciones')->nullable();
            $table->foreignId('motivo_id')->nullable()->constrained('motivo_no_entrega')->nullOnDelete();
            $table->string('receptor_nombre', 150)->nullable();
            $table->string('receptor_doc', 20)->nullable();
            $table->string('receptor_parentesco', 40)->nullable();
            $table->geography('punto', subtype: 'point', srid: 4326)->nullable();
            $table->decimal('distancia_m', 8, 1)->nullable();
            $table->date('reprogramada_para')->nullable();
            $table->timestampTz('ocurrido_en');
        });
        DB::statement("ALTER TABLE intento_entrega ADD CONSTRAINT intento_entrega_motivo_check CHECK (resultado <> 'FALLIDO' OR motivo_id IS NOT NULL)");
        DB::statement("ALTER TABLE intento_entrega ADD CONSTRAINT intento_entrega_receptor_check CHECK (resultado = 'FALLIDO' OR receptor_nombre IS NOT NULL)");
        DB::statement("ALTER TABLE intento_entrega ADD CONSTRAINT intento_entrega_domicilio_check CHECK (modo <> 'DOMICILIO' OR tarea_id IS NOT NULL)");
        DB::statement("ALTER TABLE intento_entrega ADD CONSTRAINT intento_entrega_ventanilla_check CHECK (modo <> 'VENTANILLA' OR (sucursal_id IS NOT NULL AND receptor_doc IS NOT NULL))");

        Schema::create('calificacion', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->foreignId('tarea_id')->nullable()->constrained('tarea')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->smallInteger('estrellas');
            $table->text('comentario')->nullable();
            $table->enum('origen', ['REMITENTE', 'DESTINATARIO']);
            $table->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE calificacion ADD CONSTRAINT calificacion_estrellas_check CHECK (estrellas BETWEEN 1 AND 5)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_confirmar_preguia(p_guia uuid, p_desde timestamptz, p_hasta timestamptz)
            RETURNS bigint LANGUAGE plpgsql AS $$
            DECLARE g record; v_sol bigint; v_suc bigint;
            BEGIN
              SELECT * INTO g FROM guia WHERE id = p_guia FOR UPDATE;
              IF g.estado <> 'PRE' THEN
                RAISE EXCEPTION 'La guía % ya fue confirmada (estado %)', g.numero, g.estado;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM pieza WHERE guia_id = p_guia) THEN
                RAISE EXCEPTION 'La guía % no tiene piezas', g.numero;
              END IF;
              IF g.direccion_recojo_id IS NULL THEN
                RETURN NULL;
              END IF;

              SELECT r.id INTO v_sol FROM solicitud_recojo r
              WHERE r.cliente_id = g.cliente_id AND r.direccion_id = g.direccion_recojo_id
                AND r.estado IN ('PUBLICADA','ACEPTADA','ASIGNADA')
                AND r.ventana_desde <= p_desde AND r.ventana_hasta >= p_hasta
              ORDER BY r.ventana_desde LIMIT 1;

              IF v_sol IS NULL THEN
                SELECT b.id INTO v_suc FROM direccion d JOIN branches b ON b.ciudad_id = d.ciudad_id
                WHERE d.id = g.direccion_recojo_id ORDER BY b.tipo = 'OFICINA' DESC LIMIT 1;
                v_suc := coalesce(v_suc, g.sucursal_origen_id);
                INSERT INTO solicitud_recojo (cliente_id, direccion_id, sucursal_id, ventana_desde, ventana_hasta,
                                              piezas_estimadas, origen, created_by)
                VALUES (g.cliente_id, g.direccion_recojo_id, v_suc, p_desde, p_hasta,
                        g.total_piezas, 'CLIENTE', g.created_by)
                RETURNING id INTO v_sol;
              ELSE
                UPDATE solicitud_recojo SET piezas_estimadas = coalesce(piezas_estimadas, 0) + g.total_piezas WHERE id = v_sol;
              END IF;

              INSERT INTO solicitud_recojo_guia (solicitud_id, guia_id) VALUES (v_sol, p_guia);
              UPDATE guia SET estado = 'RAS' WHERE id = p_guia;
              INSERT INTO evento_tracking (id, pieza_id, guia_id, estado, ocurrido_en, user_id, referencia)
              SELECT gen_random_uuid(), p.id, p_guia, 'RAS', now(), g.created_by,
                     jsonb_build_object('solicitud_recojo', v_sol)
              FROM pieza p WHERE p.guia_id = p_guia;
              RETURN v_sol;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS fn_confirmar_preguia');
        Schema::dropIfExists('calificacion');
        Schema::dropIfExists('intento_entrega');
        Schema::table('lectura', function (Blueprint $table) {
            $table->dropForeign(['acta_id']);
        });
        Schema::dropIfExists('acta_vehiculo');
    }
};
