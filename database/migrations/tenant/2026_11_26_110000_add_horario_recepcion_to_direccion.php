<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageCLI · CLI-14 -- "Horario habitual de recepción" de una dirección: filas de días + desde/hasta
 * (`[{"dias": [1,2,3,4,5], "desde": "09:00", "hasta": "12:00"}]`). Se precarga como ventana de
 * entrega al enviar a esa dirección (CLI-06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direccion', function (Blueprint $table) {
            $table->jsonb('horario_recepcion')->nullable()->after('celular_sitio');
        });
    }

    public function down(): void
    {
        Schema::table('direccion', fn (Blueprint $table) => $table->dropColumn('horario_recepcion'));
    }
};
