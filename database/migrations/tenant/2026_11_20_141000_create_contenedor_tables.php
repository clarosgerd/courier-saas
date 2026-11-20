<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4 -- `contenedor`+`contenedor_pieza` (sección 11 del .sql: saca/pallet/
 * ULD, se lee igual que una pieza). Cierra los 2 FK que `pieza` dejó
 * diferidos en la fase 2 (`contenedor_id`/`ubicacion_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contenedor', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 30)->unique();
            $table->enum('tipo', ['SACA', 'BULTO', 'PALLET', 'ULD', 'CARRO']);
            $table->foreignId('sucursal_origen_id')->constrained('branches');
            $table->foreignId('sucursal_destino_id')->constrained('branches');
            $table->enum('estado', ['ABIERTO', 'CERRADO', 'DESPACHADO', 'RECIBIDO', 'DESCONSOLIDADO'])->default('ABIERTO');
            $table->string('precinto', 30)->nullable();
            $table->decimal('peso_kg', 10, 2)->nullable();
            $table->timestampTz('cerrado_en')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('pieza', function (Blueprint $table) {
            $table->foreign('contenedor_id')->references('id')->on('contenedor');
            $table->foreign('ubicacion_id')->references('id')->on('ubicacion_almacen');
        });

        Schema::create('contenedor_pieza', function (Blueprint $table) {
            $table->foreignId('contenedor_id')->constrained('contenedor');
            $table->foreignUuid('pieza_id')->constrained('pieza');
            $table->timestampTz('agregada_en')->useCurrent();
            $table->timestampTz('retirada_en')->nullable();

            $table->primary(['contenedor_id', 'pieza_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contenedor_pieza');
        Schema::table('pieza', function (Blueprint $table) {
            $table->dropForeign(['contenedor_id']);
            $table->dropForeign(['ubicacion_id']);
        });
        Schema::dropIfExists('contenedor');
    }
};
