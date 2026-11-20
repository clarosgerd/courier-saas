<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2b -- mismo gesto que T62 (`replace_merchant_code_with_merchant_id`),
 * un escalón más: `rates.merchant_id` (FK a `users`) pasa a `cliente_id` (FK
 * a `cliente`, ya el reemplazo real de "comercio" desde la fase 1). Prometido
 * en la documentación de la fase 1 ("el re-apunte a cliente.id es parte de la
 * fase 2"). SÍ hay datos reales que migrar esta vez (a diferencia de T62):
 * cualquier `rate` con `merchant_id` se resuelve al `cliente` con ese
 * `user_id` (ya existe desde el backfill de la fase 1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique('rates_type_route_merchant_unique');
            $table->foreignId('cliente_id')->nullable()->after('merchant_id')->constrained('cliente')->nullOnDelete();
        });

        DB::statement(<<<'SQL'
            UPDATE rates SET cliente_id = cliente.id
            FROM cliente WHERE cliente.user_id = rates.merchant_id AND rates.merchant_id IS NOT NULL
        SQL);

        Schema::table('rates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merchant_id');
            $table->unique(['type', 'origin_city', 'destination_city', 'cliente_id'], 'rates_type_route_cliente_unique');
        });
    }

    public function down(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique('rates_type_route_cliente_unique');
            $table->foreignId('merchant_id')->nullable()->after('type')->constrained('users')->nullOnDelete();
        });

        DB::statement(<<<'SQL'
            UPDATE rates SET merchant_id = cliente.user_id
            FROM cliente WHERE cliente.id = rates.cliente_id AND rates.cliente_id IS NOT NULL
        SQL);

        Schema::table('rates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cliente_id');
            $table->unique(['type', 'origin_city', 'destination_city', 'merchant_id'], 'rates_type_route_merchant_unique');
        });
    }
};
