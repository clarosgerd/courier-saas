<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2b -- `notification_logs.shipment_id` queda tal cual para lo ya
 * registrado (histórico); las notificaciones nuevas sobre una guía usan
 * `guia_id` (UUID, no entra en una columna bigint -- mismo motivo que
 * obligó a ensanchar activity_log en la fase 2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->foreignUuid('guia_id')->nullable()->after('shipment_id')->constrained('guia')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('guia_id');
        });
    }
};
