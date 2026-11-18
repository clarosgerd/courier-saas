<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T05 del plan -- sección 5.2 del charter para `shipments`. `branch_id` (ahora
 * que `branches` existe) y `qr_transaction_id` (lo llenará el conector QR
 * real de T24, bloqueado hoy por falta de credenciales de sandbox -- la
 * columna queda lista, sin nada que la escriba todavía).
 *
 * `merchant_id`/`payment_method` del charter quedan afuera a propósito -- ver
 * el hallazgo del rol `merchant` en `users` documentado en el brain doc, no
 * se retoca `merchant_code`/`payment_type` sin que el usuario lo confirme.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('manifest_id')->constrained()->nullOnDelete();
            $table->string('qr_transaction_id')->nullable()->after('cod_amount');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
            $table->dropColumn('qr_transaction_id');
        });
    }
};
