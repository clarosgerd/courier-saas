<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-13 Carga masiva desde Excel: el cliente sube la plantilla, revisa la validación
 * fila por fila (corrige celdas o quita filas) y confirma; las guías se crean en segundo plano y
 * al final las etiquetas salen en un solo PDF.
 *
 * - `carga_masiva`: la carga, de dónde sale (dirección de recojo o sucursal), sus totales, cómo
 *   paga y el avance (creadas / fallidas).
 * - `carga_masiva_fila`: cada fila con sus celdas (`datos`), el resultado de la validación
 *   (VALIDA, ADVERTENCIA, ERROR + `mensajes`), la tarifa calculada y la guía creada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carga_masiva', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('cliente')->cascadeOnDelete();
            $table->foreignId('cliente_usuario_id')->nullable()->constrained('cliente_usuario')->nullOnDelete();
            $table->string('archivo', 200);
            $table->enum('estado', ['BORRADOR', 'PROCESANDO', 'COMPLETADA', 'CANCELADA'])->default('BORRADOR');
            $table->foreignId('direccion_recojo_id')->nullable()->constrained('direccion')->nullOnDelete();
            $table->foreignId('sucursal_origen_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('servicio_id')->nullable()->constrained('servicio')->nullOnDelete();
            $table->jsonb('confirmacion')->nullable(); // recojo, pago y factura elegidos al confirmar
            $table->integer('total_filas')->default(0);
            $table->integer('creadas')->default(0);
            $table->integer('fallidas')->default(0);
            $table->string('etiquetas_path')->nullable();
            $table->timestampTz('confirmada_en')->nullable();
            $table->timestampTz('terminada_en')->nullable();
            $table->timestampsTz();

            $table->index(['cliente_id', 'created_at']);
        });

        Schema::create('carga_masiva_fila', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carga_id')->constrained('carga_masiva')->cascadeOnDelete();
            $table->integer('nro_fila');
            $table->jsonb('datos');
            $table->enum('estado', ['VALIDA', 'ADVERTENCIA', 'ERROR']);
            $table->jsonb('mensajes')->nullable();
            $table->decimal('total', 12, 2)->nullable();
            $table->foreignUuid('guia_id')->nullable()->constrained('guia')->nullOnDelete();
            $table->text('error_creacion')->nullable();
            $table->timestampsTz();

            $table->index(['carga_id', 'estado']);
            $table->unique(['carga_id', 'nro_fila']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carga_masiva_fila');
        Schema::dropIfExists('carga_masiva');
    }
};
