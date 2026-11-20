<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 -- desglose del precio (`guia_cargo`) y seguro opcional por guía
 * (`guia_seguro`+`guia_seguro_item`, sección 8 del .sql). El trigger
 * `fn_guia_valida_seguro`/`fn_valida_seguro_electronico` del .sql depende de
 * `servicio.admite_seguro` (fase 3, no existe todavía) -- queda sin migrar
 * hasta esa fase; las tablas sí se crean ahora porque son propias de la guía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guia_cargo', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia')->cascadeOnDelete();
            $table->string('concepto', 12);
            $table->string('descripcion', 120)->nullable();
            $table->decimal('base_calculo', 12, 2)->nullable();
            $table->decimal('importe', 12, 2);
        });

        Schema::create('guia_seguro', function (Blueprint $table) {
            $table->foreignUuid('guia_id')->primary()->constrained('guia')->cascadeOnDelete();
            $table->enum('categoria', ['ELECTRONICO', 'FRAGIL', 'GENERAL']);
            $table->string('aseguradora', 120)->nullable();
            $table->string('nro_certificado', 40)->nullable();
            $table->decimal('valor_asegurado', 12, 2);
            $table->decimal('tasa', 6, 4);
            $table->decimal('prima', 12, 2);
            $table->text('contenido');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('guia_seguro_item', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('guia_id')->constrained('guia_seguro', 'guia_id')->cascadeOnDelete();
            $table->string('articulo', 40);
            $table->string('marca', 60)->nullable();
            $table->string('modelo', 80);
            $table->string('serie_imei', 60);
            $table->enum('estado', ['NUEVO', 'USADO', 'REACONDICIONADO']);
            $table->smallInteger('cantidad')->default(1);
            $table->decimal('valor_unitario', 12, 2);
            $table->decimal('valor_total', 12, 2)->storedAs('cantidad * valor_unitario');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guia_seguro_item');
        Schema::dropIfExists('guia_seguro');
        Schema::dropIfExists('guia_cargo');
    }
};
