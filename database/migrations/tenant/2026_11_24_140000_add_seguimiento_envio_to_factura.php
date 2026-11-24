<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-13 -- seguimiento del envío a ERPbo: intentos, último error (para "reintentar
 * enviadas con error" y el banner "ERPbo no responde"), anulación con motivo y quién la generó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->smallInteger('intentos')->default(0)->after('erp_respuesta');
            $table->text('ultimo_error')->nullable()->after('intentos');
            $table->timestampTz('ultimo_intento_en')->nullable()->after('ultimo_error');
            $table->timestampTz('anulada_en')->nullable()->after('emitida_en');
            $table->string('motivo_anulacion', 200)->nullable()->after('anulada_en');
            $table->foreignId('created_by')->nullable()->after('created_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('factura', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['intentos', 'ultimo_error', 'ultimo_intento_en', 'anulada_en', 'motivo_anulacion']);
        });
    }
};
