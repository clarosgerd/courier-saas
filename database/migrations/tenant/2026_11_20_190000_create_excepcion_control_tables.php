<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 9 (control) -- `regla_excepcion`+`excepcion` (sección 14 del .sql).
 * Detección de anomalías operativas (pieza sin lectura hace N horas, faltante
 * de manifiesto, fuera de secuencia, etc.) -- las reglas son configurables
 * por tenant/empresa (cada uno ya tiene su propia BD), `excepcion` es la
 * instancia real detectada contra una guía/pieza/manifiesto/sucursal.
 * `usuario_id` del .sql -> `user_id` (`responsable_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regla_excepcion', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->enum('tipo', [
                'SIN_LECTURA', 'FUERA_SECUENCIA', 'FALTANTE_MANIFIESTO', 'SOBRANTE', 'RIESGO_SLA',
                'DANO', 'CAMBIO_NO_APLICADO', 'SIN_SINCRONIZAR',
            ]);
            $table->string('descripcion', 200);
            $table->jsonb('parametros')->default('{}'); // {"horas":24,"estados":["ALO","HUB"]}
            $table->enum('severidad', ['BAJA', 'MEDIA', 'ALTA']);
            $table->string('rol_notificar', 30)->nullable();
            $table->boolean('activa')->default(true);
        });

        Schema::create('excepcion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('regla_id')->nullable()->constrained('regla_excepcion')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('severidad', 6);
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignUuid('pieza_id')->nullable()->constrained('pieza')->nullOnDelete();
            $table->foreignId('manifiesto_id')->nullable()->constrained('manifiesto')->nullOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->text('detalle')->nullable();
            $table->enum('estado', ['ABIERTA', 'EN_GESTION', 'CERRADA'])->default('ABIERTA');
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolucion', 20)->nullable();
            $table->timestampTz('detectada_en')->useCurrent();
            $table->timestampTz('cerrada_en')->nullable();
        });
        DB::statement("ALTER TABLE excepcion ADD CONSTRAINT excepcion_resolucion_check CHECK (resolucion IS NULL OR resolucion IN ('ENCONTRADA','REPROGRAMADA','RECLAMO','PERDIDA','FALSA_ALARMA'))");
        DB::statement('CREATE INDEX ix_excepcion_abierta ON excepcion (estado, severidad) WHERE estado <> \'CERRADA\'');
        // Una sola excepción abierta por pieza y tipo.
        DB::statement("CREATE UNIQUE INDEX ux_excepcion_pieza_tipo ON excepcion (pieza_id, tipo) WHERE estado <> 'CERRADA'");
    }

    public function down(): void
    {
        Schema::dropIfExists('excepcion');
        Schema::dropIfExists('regla_excepcion');
    }
};
