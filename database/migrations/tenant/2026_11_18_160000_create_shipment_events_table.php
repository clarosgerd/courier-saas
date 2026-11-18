<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T18 del plan: historial de la guia (cada cambio de estado, quien lo hizo y
 * cuando) -- mas especifico que activity_log (T07, auditoria generica de
 * cualquier atributo). Pensado para lo que ve un cliente/comercio rastreando
 * su envio ("Creada 10:00 -> Recogida 10:30 -> En transito 14:00 ..."), no
 * para auditoria interna de cambios de datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('note')->nullable();
            $table->foreignId('caused_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['shipment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
    }
};
