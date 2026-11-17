<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->string('tracking_number', 20)->unique();

            // Snapshot de texto para imprimir en la guia — nunca se filtra/agrupa por estos
            // campos (para eso estan origin_city/destination_city abajo, columnas reales).
            $table->string('sender_name');
            $table->string('sender_phone', 30);
            $table->text('sender_address');
            $table->string('recipient_name');
            $table->string('recipient_phone', 30);
            $table->text('recipient_address');

            // Columnas reales (no JSONB) porque rates las usa para calcular tarifa por zona
            // (ver revision tecnica del charter).
            $table->string('origin_city', 100);
            $table->string('destination_city', 100);

            // PostGIS: punto real de recojo/entrega para la app del mensajero.
            $table->geography('origin_point', subtype: 'point', srid: 4326)->nullable();
            $table->geography('destination_point', subtype: 'point', srid: 4326)->nullable();

            $table->enum('status', [
                'pending', 'picked_up', 'in_transit', 'delivered', 'failed', 'cancelled',
            ])->default('pending');

            $table->enum('payment_type', ['cod', 'prepaid'])->default('cod');
            $table->decimal('cod_amount', 10, 2)->default(0);
            $table->decimal('shipping_fee', 10, 2)->default(0);

            $table->foreignId('courier_id')->nullable()->constrained('users')->nullOnDelete();

            $table->foreignId('settlement_id')->nullable();

            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index(['origin_city', 'destination_city']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
    }
};
