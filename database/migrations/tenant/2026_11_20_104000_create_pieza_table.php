<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 -- `pieza` (sección 8 del .sql): la unidad real de control (no la
 * guía) -- "Toda lectura, consolidación y evento de tracking se registra por
 * pieza" (principio de diseño #1 del documento guía). `contenedor_id`/
 * `ubicacion_id` quedan sin FK, se agregan en la fase 4 (Almacén).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pieza', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('guia_id')->constrained('guia')->cascadeOnDelete();
            $table->smallInteger('nro_pieza');
            $table->string('codigo', 30);
            $table->string('tipo_embalaje', 10)->nullable();
            $table->foreign('tipo_embalaje')->references('codigo')->on('tipo_embalaje');
            $table->string('descripcion', 200)->nullable();
            $table->decimal('peso_kg', 10, 2)->nullable();
            $table->decimal('largo_cm', 8, 1)->nullable();
            $table->decimal('ancho_cm', 8, 1)->nullable();
            $table->decimal('alto_cm', 8, 1)->nullable();
            $table->char('estado', 3)->default('PRE');
            $table->foreign('estado')->references('codigo')->on('estado_tracking');
            $table->unsignedBigInteger('contenedor_id')->nullable(); // FK en fase 4 (contenedor)
            $table->unsignedBigInteger('ubicacion_id')->nullable(); // FK en fase 4 (ubicacion_almacen)
            $table->boolean('etiqueta_impresa')->default(false);
            $table->timestamps();

            $table->unique('codigo');
            $table->unique(['guia_id', 'nro_pieza']);
        });

        DB::statement('ALTER TABLE pieza ADD CONSTRAINT pieza_nro_pieza_check CHECK (nro_pieza > 0)');
        DB::statement('ALTER TABLE pieza ADD CONSTRAINT pieza_peso_check CHECK (peso_kg IS NULL OR peso_kg >= 0)');
        DB::statement('ALTER TABLE pieza ADD CONSTRAINT pieza_largo_check CHECK (largo_cm IS NULL OR largo_cm >= 0)');
        DB::statement('ALTER TABLE pieza ADD CONSTRAINT pieza_ancho_check CHECK (ancho_cm IS NULL OR ancho_cm >= 0)');
        DB::statement('ALTER TABLE pieza ADD CONSTRAINT pieza_alto_check CHECK (alto_cm IS NULL OR alto_cm >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pieza');
    }
};
