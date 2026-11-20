<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fase 5 -- `jornada` (sección 10 del .sql): turno del mensajero. `personal_id` del .sql -> `user_id` (RBAC propio no migrado, fase 1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jornada', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculo')->nullOnDelete();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->date('fecha');
            $table->timestampTz('inicio')->nullable();
            $table->timestampTz('fin')->nullable();
            $table->integer('km_inicio')->nullable();
            $table->integer('km_fin')->nullable();
            $table->enum('estado', ['ABIERTA', 'CERRADA', 'CUADRADA'])->default('ABIERTA');

            $table->unique(['user_id', 'fecha']);
        });
        DB::statement('ALTER TABLE jornada ADD CONSTRAINT jornada_km_check CHECK (km_fin IS NULL OR km_inicio IS NULL OR km_fin >= km_inicio)');
    }

    public function down(): void
    {
        Schema::dropIfExists('jornada');
    }
};
