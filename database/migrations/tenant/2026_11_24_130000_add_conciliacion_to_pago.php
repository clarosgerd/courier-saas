<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * StageADMIN · ADM-11 -- conciliación de pagos QR: sin pasarela integrada todavía, un pago QR se
 * registra confirmado a mano en el mostrador (con la referencia que muestra el cliente). El cajero
 * lo concilia contra el extracto del banco: quién y cuándo, o lo rechaza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pago', function (Blueprint $table) {
            $table->timestampTz('conciliado_en')->nullable()->after('pagado_en');
            $table->foreignId('conciliado_por')->nullable()->after('conciliado_en')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pago', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conciliado_por');
            $table->dropColumn('conciliado_en');
        });
    }
};
