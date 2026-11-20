<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 8 -- `enlace_destinatario`+`solicitud_cambio_entrega`+`mensaje_entrante`
 * (sección 12b del .sql): autogestión del destinatario por WhatsApp, con
 * `fn_valida_cambio_destinatario()` real de Postgres -- la única invariante
 * de esta fase que vale la pena hacer cumplir en la base (igual criterio que
 * `fn_guia_valida_seguro` en la fase 3): lee `guia`+`servicio` y decide si el
 * cambio se aplica, queda pendiente de pago/aprobación, o se rechaza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enlace_destinatario', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->char('token_hash', 64)->unique();
            $table->string('celular', 20);
            $table->timestampTz('expira_en');
            $table->integer('usos')->default(0);
            $table->timestampTz('ultimo_uso')->nullable();
            $table->boolean('revocado')->default(false);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('solicitud_cambio_entrega', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia');
            $table->enum('tipo', ['FECHA', 'DIRECCION', 'RETIRO_SUCURSAL', 'AUTORIZADO', 'INSTRUCCION']);
            $table->enum('canal', ['WHATSAPP', 'WEB', 'CALLCENTER'])->default('WHATSAPP');
            $table->date('nueva_fecha')->nullable();
            $table->string('nueva_franja', 6)->nullable();
            $table->foreignId('nueva_direccion_id')->nullable()->constrained('direccion')->nullOnDelete();
            $table->foreignId('sucursal_retiro_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('autorizado_nombre', 150)->nullable();
            $table->string('autorizado_doc', 20)->nullable();
            $table->string('autorizado_relacion', 40)->nullable();
            $table->text('instrucciones')->nullable();
            $table->text('audio_url')->nullable();
            $table->jsonb('valores_anteriores')->nullable();
            $table->boolean('verificado_otp')->default(false);
            $table->decimal('recargo', 12, 2)->default(0);
            $table->foreignId('pago_id')->nullable()->constrained('pago')->nullOnDelete();
            $table->enum('estado', ['PENDIENTE_PAGO', 'PENDIENTE_APROBACION', 'APLICADA', 'RECHAZADA', 'VENCIDA'])->default('APLICADA');
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->timestampTz('solicitado_en')->useCurrent();
        });
        DB::statement("ALTER TABLE solicitud_cambio_entrega ADD CONSTRAINT sce_fecha_check CHECK (tipo <> 'FECHA' OR nueva_fecha IS NOT NULL)");
        DB::statement("ALTER TABLE solicitud_cambio_entrega ADD CONSTRAINT sce_direccion_check CHECK (tipo <> 'DIRECCION' OR nueva_direccion_id IS NOT NULL)");
        DB::statement("ALTER TABLE solicitud_cambio_entrega ADD CONSTRAINT sce_retiro_check CHECK (tipo <> 'RETIRO_SUCURSAL' OR sucursal_retiro_id IS NOT NULL)");
        DB::statement("ALTER TABLE solicitud_cambio_entrega ADD CONSTRAINT sce_autorizado_check CHECK (tipo <> 'AUTORIZADO' OR (autorizado_nombre IS NOT NULL AND autorizado_doc IS NOT NULL))");
        DB::statement("ALTER TABLE solicitud_cambio_entrega ADD CONSTRAINT sce_instruccion_check CHECK (tipo <> 'INSTRUCCION' OR coalesce(instrucciones, audio_url) IS NOT NULL)");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION fn_valida_cambio_destinatario() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE g record; s record;
            BEGIN
              SELECT * INTO g FROM guia WHERE id = NEW.guia_id;
              SELECT * INTO s FROM servicio WHERE id = g.servicio_id;

              IF NEW.canal <> 'CALLCENTER' AND NOT g.permite_cambios_destinatario THEN
                RAISE EXCEPTION 'El remitente no permite cambios en la guía %', g.numero;
              END IF;
              IF g.estado IN ('RUT','ENT','DEV','ANU') THEN
                RAISE EXCEPTION 'La guía % ya no admite cambios (estado %)', g.numero, g.estado;
              END IF;
              IF NEW.tipo = 'FECHA' THEN
                IF s.id IS NOT NULL AND NOT s.permite_cambio_fecha THEN
                  RAISE EXCEPTION 'El servicio % no permite cambiar la fecha', s.codigo;
                END IF;
                IF s.id IS NOT NULL AND NEW.nueva_fecha > current_date + s.max_dias_reprogramar + 2 THEN
                  RAISE EXCEPTION 'La nueva fecha supera el máximo de % días hábiles', s.max_dias_reprogramar;
                END IF;
              END IF;
              IF NEW.tipo IN ('DIRECCION','RETIRO_SUCURSAL') THEN
                IF s.id IS NOT NULL AND NOT s.permite_cambio_lugar THEN
                  RAISE EXCEPTION 'El servicio % no permite cambiar el lugar de entrega', s.codigo;
                END IF;
                IF NEW.canal <> 'CALLCENTER' AND NOT NEW.verificado_otp THEN
                  RAISE EXCEPTION 'El cambio de lugar requiere verificación por código';
                END IF;
                IF (s.id IS NOT NULL AND s.cambio_lugar_requiere_aprobacion) OR g.asegurado THEN
                  NEW.estado := 'PENDIENTE_APROBACION';
                ELSIF NEW.recargo > 0 AND NEW.pago_id IS NULL THEN
                  NEW.estado := 'PENDIENTE_PAGO';
                END IF;
              END IF;
              IF NEW.tipo = 'AUTORIZADO' THEN
                IF g.asegurado OR (s.id IS NOT NULL AND NOT s.permite_autorizado) THEN
                  RAISE EXCEPTION 'En la guía % solo puede recibir el destinatario', g.numero;
                END IF;
                IF NEW.canal <> 'CALLCENTER' AND NOT NEW.verificado_otp THEN
                  RAISE EXCEPTION 'Autorizar a otra persona requiere verificación por código';
                END IF;
              END IF;
              RETURN NEW;
            END $$;

            CREATE TRIGGER tg_valida_cambio_destinatario BEFORE INSERT ON solicitud_cambio_entrega
              FOR EACH ROW EXECUTE FUNCTION fn_valida_cambio_destinatario();
        SQL);

        Schema::create('mensaje_entrante', function (Blueprint $table) {
            $table->id();
            $table->string('canal', 10)->default('WHATSAPP');
            $table->string('celular', 20);
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignId('notificacion_id')->nullable()->constrained('notificacion')->nullOnDelete();
            $table->enum('tipo', ['BOTON', 'TEXTO', 'AUDIO', 'UBICACION', 'IMAGEN']);
            $table->text('contenido')->nullable();
            $table->jsonb('payload')->nullable();
            $table->string('proveedor_id', 100)->nullable()->unique();
            $table->timestampTz('recibido_en')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mensaje_entrante');
        DB::unprepared('DROP TRIGGER IF EXISTS tg_valida_cambio_destinatario ON solicitud_cambio_entrega');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_valida_cambio_destinatario');
        Schema::dropIfExists('solicitud_cambio_entrega');
        Schema::dropIfExists('enlace_destinatario');
    }
};
