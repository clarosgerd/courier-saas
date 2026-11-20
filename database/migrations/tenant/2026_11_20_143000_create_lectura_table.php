<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4 -- `lectura` (sección 11 del .sql): cada lectura de código de barras
 * en almacén o vehículo. `id` es UUID (como `pieza`/`evento_tracking`): el
 * lector de mano o la app del mensajero la generan sin conexión. `ruta_id`/
 * `acta_id` quedan sin FK (fase 5, `ruta`/`acta_vehiculo` no existen
 * todavía); `usuario_id`/`dispositivo_id` del .sql -> `user_id` (RBAC propio
 * no migrado, ver fase 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lectura', function (Blueprint $table) {
            $table->uuid('id');
            $table->primary('id'); // ver nota de la fase 2 sobre por qué ->primary() fluent no sirve acá si algo se autoreferenciara
            $table->enum('tipo', [
                'LLEGADA', 'SALIDA', 'UBICACION', 'CONSOLIDACION', 'DESCONSOLIDACION',
                'CARGA_VEHICULO', 'DESCARGA_VEHICULO', 'INVENTARIO',
            ]);
            $table->foreignUuid('pieza_id')->nullable()->constrained('pieza')->nullOnDelete();
            $table->foreignId('contenedor_id')->nullable()->constrained('contenedor')->nullOnDelete();
            $table->foreignId('almacen_id')->nullable()->constrained('almacen')->nullOnDelete();
            $table->foreignId('ubicacion_id')->nullable()->constrained('ubicacion_almacen')->nullOnDelete();
            $table->unsignedBigInteger('ruta_id')->nullable(); // FK en fase 5 (ruta)
            $table->unsignedBigInteger('acta_id')->nullable(); // FK en fase 5 (acta_vehiculo)
            $table->foreignId('inventario_id')->nullable()->constrained('inventario')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('codigo_leido', 40);
            $table->enum('resultado', ['OK', 'AJENA', 'DUPLICADA', 'DESCONOCIDA'])->default('OK');
            $table->timestampTz('leido_en');

            $table->index(['pieza_id', 'leido_en']);
        });

        DB::statement('ALTER TABLE lectura ADD CONSTRAINT lectura_pieza_o_contenedor_check CHECK (num_nonnulls(pieza_id, contenedor_id) >= 1 OR resultado = \'DESCONOCIDA\')');
    }

    public function down(): void
    {
        Schema::dropIfExists('lectura');
    }
};
