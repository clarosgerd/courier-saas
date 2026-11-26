<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-10 "Pedir horario especial": el cliente necesita un recojo fuera de sus ventanas
 * asignadas; queda "Esperando aprobación" hasta que la empresa lo aprueba (la solicitud de recojo
 * pasa a ese horario, autorizado fuera de ventana) o lo rechaza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recojo_horario_especial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitud_id')->constrained('solicitud_recojo')->cascadeOnDelete();
            $table->timestampTz('desde');
            $table->timestampTz('hasta');
            $table->text('motivo')->nullable();
            $table->enum('estado', ['PENDIENTE', 'APROBADO', 'RECHAZADO', 'CANCELADO'])->default('PENDIENTE');
            $table->foreignId('pedido_por')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
            $table->text('respuesta')->nullable();
            $table->timestampsTz();

            $table->index(['estado', 'created_at']);
        });
        DB::statement('ALTER TABLE recojo_horario_especial ADD CONSTRAINT recojo_horario_especial_ventana_check CHECK (hasta > desde)');
    }

    public function down(): void
    {
        Schema::dropIfExists('recojo_horario_especial');
    }
};
