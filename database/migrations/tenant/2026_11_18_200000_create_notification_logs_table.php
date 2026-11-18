<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T20 del plan: registro de cada notificacion realmente enviada (no solo la
 * bandeja 'notifications' del propio destinatario). Esquema literal del charter
 * (id, shipment_id, channel, recipient, status, error_message, created_at),
 * salvo shipment_id nullable -- el charter no contemplaba notificaciones que no
 * son sobre una guia (ej. liquidacion COD aprobada, T22), y este log tiene que
 * poder registrar esas tambien. Canal 'webhook' (el charter lo lista junto a
 * database/broadcast/mail) queda fuera de esta tanda: es para integraciones de
 * comercio (T62/T67), que todavia no existen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20);
            $table->string('recipient')->nullable();
            $table->string('status', 10);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at');

            $table->index(['channel', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};
