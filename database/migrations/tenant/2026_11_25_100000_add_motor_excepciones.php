<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-16 motor de reglas de excepción + bandeja (LOG-02):
 * - `regla_excepcion.responsable_id`: "responsable por defecto" de la spec; las excepciones que
 *   detecta la regla nacen asignadas a esa persona.
 * - `excepcion_nota`: comentarios del panel de detalle (quién, cuándo, qué).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regla_excepcion', function (Blueprint $table) {
            $table->foreignId('responsable_id')->nullable()->after('rol_notificar')->constrained('users')->nullOnDelete();
        });

        Schema::create('excepcion_nota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('excepcion_id')->constrained('excepcion')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('texto');
            $table->timestampTz('created_at');

            $table->index(['excepcion_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excepcion_nota');
        Schema::table('regla_excepcion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsable_id');
        });
    }
};
