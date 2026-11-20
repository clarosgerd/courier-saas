<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fase 4 (Almacén y consolidación) -- `almacen`/`zona_almacen`/`ubicacion_almacen` (sección 11 del .sql). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('almacen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->string('nombre', 80);
            $table->enum('tipo', ['GENERAL', 'VALORES', 'REFRIGERADO', 'DEVOLUCIONES', 'RETENIDOS'])->default('GENERAL');
            $table->boolean('activo')->default(true);
        });

        Schema::create('zona_almacen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('almacen_id')->constrained('almacen');
            $table->string('codigo', 10);
            $table->string('nombre', 80);
            $table->enum('tipo', ['GENERAL', 'EXPRESS', 'VALORES', 'REFRIGERADO', 'DESPACHO', 'REPARTO', 'DEVOLUCIONES', 'CUSTODIA'])->default('GENERAL');
            $table->foreignId('sucursal_destino_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->boolean('activa')->default(true);

            $table->unique(['almacen_id', 'codigo']);
        });

        Schema::create('ubicacion_almacen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('almacen_id')->constrained('almacen');
            $table->foreignId('zona_id')->nullable()->constrained('zona_almacen')->nullOnDelete();
            $table->string('codigo', 20);
            $table->enum('tipo', ['ESTANTE', 'RACK', 'PISO', 'JAULA', 'CAJA'])->default('ESTANTE');
            $table->string('descripcion', 80)->nullable();
            $table->integer('capacidad_piezas')->nullable();
            $table->boolean('activa')->default(true);

            $table->unique(['almacen_id', 'codigo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ubicacion_almacen');
        Schema::dropIfExists('zona_almacen');
        Schema::dropIfExists('almacen');
    }
};
