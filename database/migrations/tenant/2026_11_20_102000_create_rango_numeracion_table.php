<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 -- rangos de numeración de guía por sucursal (sección 6.1 del .sql).
 * Sin `dispositivo_id`: la columna existe en el .sql para que la app offline
 * del mensajero numere sin conexión (`dispositivo` es parte del RBAC propio
 * del .sql que no se migró, ver fase 1) -- fuera de alcance mientras no exista
 * StageMESSENGER. El reparto por sucursal sigue intacto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rango_numeracion', function (Blueprint $table) {
            $table->id();
            $table->enum('tipo', ['GUIA', 'AWB', 'CONTENEDOR', 'MANIFIESTO'])->default('GUIA');
            $table->foreignId('sucursal_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedBigInteger('desde');
            $table->unsignedBigInteger('hasta');
            $table->unsignedBigInteger('siguiente');
            $table->boolean('activo')->default(true);
            $table->timestamp('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE rango_numeracion ADD CONSTRAINT rango_numeracion_rango_check CHECK (hasta >= desde AND siguiente BETWEEN desde AND hasta + 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('rango_numeracion');
    }
};
