<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fase 5 -- `ruta`+`tarea` (sección 10 del .sql). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ruta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->nullable()->constrained('jornada')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculo')->nullOnDelete();
            $table->date('fecha');
            $table->enum('estado', ['PLANIFICADA', 'CARGADA', 'EN_CURSO', 'CERRADA'])->default('PLANIFICADA');
            $table->decimal('distancia_km', 8, 2)->nullable();
            $table->integer('duracion_min')->nullable();
            $table->timestampTz('optimizada_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('tarea', function (Blueprint $table) {
            $table->id();
            $table->enum('tipo', ['RECOJO', 'ENTREGA', 'DEVOLUCION']);
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->foreignId('solicitud_id')->nullable()->constrained('solicitud_recojo')->nullOnDelete();
            $table->foreignId('ruta_id')->nullable()->constrained('ruta')->nullOnDelete();
            $table->smallInteger('orden')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->geography('punto', subtype: 'point', srid: 4326);
            $table->timestampTz('ventana_desde')->nullable();
            $table->timestampTz('ventana_hasta')->nullable();
            $table->timestampTz('eta')->nullable();
            $table->enum('estado', ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO', 'COMPLETADA', 'FALLIDA', 'CANCELADA'])->default('PENDIENTE');
            $table->timestampTz('asignada_en')->nullable();
            $table->timestampTz('atendida_en')->nullable();
            $table->timestampTz('cerrada_en')->nullable();
            $table->text('observaciones')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'estado']);
            $table->index(['ruta_id', 'orden']);
        });
        DB::statement("ALTER TABLE tarea ADD CONSTRAINT tarea_recojo_o_guia_check CHECK ((tipo = 'RECOJO' AND solicitud_id IS NOT NULL) OR (tipo <> 'RECOJO' AND guia_id IS NOT NULL))");

        // Cierra el FK que `lectura` (fase 4) dejó diferido para `ruta_id`.
        Schema::table('lectura', function (Blueprint $table) {
            $table->foreign('ruta_id')->references('id')->on('ruta')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lectura', function (Blueprint $table) {
            $table->dropForeign(['ruta_id']);
        });
        Schema::dropIfExists('tarea');
        Schema::dropIfExists('ruta');
    }
};
