<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter para `rates`. Solo `zone_name`
 * (etiqueta legible, ej. "Zona Norte"): `min_weight`/`max_weight` quedan
 * afuera a propósito -- el charter describe una tarifa por franja de peso,
 * pero ZoneRateStrategy (T17) todavía no tiene esa lógica, y agregar las
 * columnas sin la estrategia que las use sería esquema muerto. Ver nota en
 * el brain doc.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->string('zone_name')->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->dropColumn('zone_name');
        });
    }
};
