<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter pide `lat`/`lng` sueltos; se usa un
 * punto PostGIS (`geography`) en su lugar, igual que `origin_point`/
 * `destination_point` de `shipments` (T18) -- misma razón que la revisión
 * técnica original del charter señaló para esos: consultas de proximidad
 * nativas e indexadas en vez de 2 columnas sueltas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('city', 100);
            $table->text('address');
            $table->geography('location', subtype: 'point', srid: 4326)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
