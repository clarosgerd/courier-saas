<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ADM-15 · Webhook de Meta: cuándo se entregó y se leyó cada notificación (lo informa Meta). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notificacion', function (Blueprint $table) {
            $table->timestampTz('entregada_en')->nullable()->after('enviada_en');
            $table->timestampTz('leida_en')->nullable()->after('entregada_en');
            $table->index('proveedor_id');
        });
    }

    public function down(): void
    {
        Schema::table('notificacion', function (Blueprint $table) {
            $table->dropIndex(['proveedor_id']);
            $table->dropColumn(['entregada_en', 'leida_en']);
        });
    }
};
