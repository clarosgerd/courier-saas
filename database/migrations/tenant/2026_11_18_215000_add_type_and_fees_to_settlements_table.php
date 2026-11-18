<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter para `settlements`. Solo columnas:
 * `type` queda en 'driver_closing' por default (lo único que existe hoy,
 * T22); 'merchant_payout' no tiene todavía ni modelo Comercio ni acción que
 * lo cree. `total_fees_deducted`/`net_amount` tampoco los calcula nadie
 * aún -- CreateSettlementAction (T22) sigue usando solo `total_collected`
 * tal cual. Documentado en el brain doc, no se toca la lógica en esta tanda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settlements', function (Blueprint $table) {
            $table->string('type', 30)->default('driver_closing')->after('id');
            $table->decimal('total_fees_deducted', 10, 2)->nullable()->after('total_collected');
            $table->decimal('net_amount', 10, 2)->nullable()->after('total_fees_deducted');
        });
    }

    public function down(): void
    {
        Schema::table('settlements', function (Blueprint $table) {
            $table->dropColumn(['type', 'total_fees_deducted', 'net_amount']);
        });
    }
};
