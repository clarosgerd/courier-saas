<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter para `shipment_events`. Para T48
 * (POD: foto, firma, cobro), app móvil, todavía sin construir -- la columna
 * queda lista. `lat`/`lng` sueltos a propósito (a diferencia de
 * `branches`/`shipments`, que SI usan PostGIS): esto es una lectura puntual
 * de GPS en el momento del evento para el historial, no algo que se vaya a
 * consultar por proximidad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipment_events', function (Blueprint $table) {
            $table->string('pod_photo_url')->nullable()->after('note');
            $table->string('signature_url')->nullable()->after('pod_photo_url');
            $table->decimal('lat', 10, 7)->nullable()->after('signature_url');
            $table->decimal('lng', 10, 7)->nullable()->after('lat');
        });
    }

    public function down(): void
    {
        Schema::table('shipment_events', function (Blueprint $table) {
            $table->dropColumn(['pod_photo_url', 'signature_url', 'lat', 'lng']);
        });
    }
};
