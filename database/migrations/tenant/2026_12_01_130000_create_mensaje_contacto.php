<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageWEB · WEB-05/06 y StageADMIN · ADM-23 Mensajes de contacto (modelo v14: `mensaje_contacto`).
 *
 * Lo que llega desde "Contáctenos" (consulta, cotización para empresa, reclamo, sugerencia, trabaja
 * con nosotros, otro) y las solicitudes de cuenta corporativa ("Quiero una cuenta corporativa"), con
 * su número de seguimiento, el estado de atención, quién lo atiende y sus respuestas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mensaje_contacto', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->enum('asunto', ['CONSULTA', 'COTIZACION_EMPRESA', 'RECLAMO', 'SUGERENCIA', 'TRABAJO', 'OTRO', 'CUENTA_CORPORATIVA']);
            $table->string('nombre', 150);
            $table->string('email', 150)->nullable();
            $table->string('celular', 20)->nullable();
            $table->string('ciudad', 80)->nullable();
            $table->string('guia_numero', 30)->nullable();
            $table->text('mensaje')->nullable();
            $table->string('adjunto_url')->nullable();
            /** Solicitud corporativa: razón social, NIT, cargo, envíos por mes. */
            $table->jsonb('datos')->nullable();
            $table->enum('estado', ['NUEVO', 'EN_ATENCION', 'RESPONDIDO', 'CERRADO', 'SPAM'])->default('NUEVO');
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cliente_id')->nullable()->constrained('cliente')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('primera_respuesta_en')->nullable();
            $table->timestampTz('cerrado_en')->nullable();
            $table->index(['estado', 'created_at']);
        });

        Schema::create('mensaje_respuesta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mensaje_id')->constrained('mensaje_contacto')->cascadeOnDelete();
            $table->enum('canal', ['EMAIL', 'WHATSAPP', 'NOTA']);
            $table->text('texto');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mensaje_respuesta');
        Schema::dropIfExists('mensaje_contacto');
    }
};
