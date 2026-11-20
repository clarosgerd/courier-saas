<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5 (Operación de campo) -- `tipo_transporte`+`vehiculo` (sección 4 del
 * .sql, "Personal y flota"). No estaban en ninguna fase anterior del plan
 * (hueco real: `jornada`/`ruta` los necesitan) -- mismo criterio que
 * `tipo_carga`/`tipo_embalaje` en la fase 2 o `servicio` en la fase 3: se
 * agregan como prerrequisito de esta fase, no una fase aparte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipo_transporte', function (Blueprint $table) {
            $table->string('codigo', 8)->primary();
            $table->string('descripcion', 60);
            $table->enum('ambito', ['LOCAL', 'TRONCAL', 'AEREO']);
        });

        Schema::create('vehiculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sucursal_id')->constrained('branches');
            $table->string('placa', 12);
            $table->string('tipo_transporte', 8);
            $table->foreign('tipo_transporte')->references('codigo')->on('tipo_transporte');
            $table->string('descripcion', 80)->nullable();
            $table->string('marca', 40)->nullable();
            $table->string('modelo', 60)->nullable();
            $table->smallInteger('anio')->nullable();
            $table->decimal('capacidad_kg', 10, 2);
            $table->decimal('caja_largo_cm', 8, 1)->nullable();
            $table->decimal('caja_ancho_cm', 8, 1)->nullable();
            $table->decimal('caja_alto_cm', 8, 1)->nullable();
            $table->decimal('capacidad_m3', 8, 3);
            $table->boolean('es_propio')->default(true);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique('placa');
        });
        DB::statement('ALTER TABLE vehiculo ADD CONSTRAINT vehiculo_capacidad_kg_check CHECK (capacidad_kg > 0)');
        DB::statement('ALTER TABLE vehiculo ADD CONSTRAINT vehiculo_capacidad_m3_check CHECK (capacidad_m3 > 0)');

        DB::table('tipo_transporte')->insert([
            ['codigo' => 'MOTO', 'descripcion' => 'Motocicleta', 'ambito' => 'LOCAL'],
            ['codigo' => 'FURGON', 'descripcion' => 'Furgoneta', 'ambito' => 'LOCAL'],
            ['codigo' => 'CAMION', 'descripcion' => 'Camión', 'ambito' => 'TRONCAL'],
            ['codigo' => 'BUS', 'descripcion' => 'Bus interdepartamental', 'ambito' => 'TRONCAL'],
            ['codigo' => 'AVION', 'descripcion' => 'Avión', 'ambito' => 'AEREO'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo');
        Schema::dropIfExists('tipo_transporte');
    }
};
