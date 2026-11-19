<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T21 del plan: etiqueta PDF generada en cola (queue:work -- Horizon sigue
 * bloqueado en Windows, ver T07). `label_path` queda null hasta que el job
 * termina; el endpoint de descarga usa eso para distinguir "todavía
 * generándose" de "ya está".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('label_path')->nullable()->after('qr_transaction_id');
            $table->timestamp('label_generated_at')->nullable()->after('label_path');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn(['label_path', 'label_generated_at']);
        });
    }
};
