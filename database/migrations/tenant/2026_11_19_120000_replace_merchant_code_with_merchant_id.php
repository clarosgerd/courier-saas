<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T62 del plan -- continúa el retrofit de la migración anterior: `merchant_code`
 * (texto libre, T17) se reemplaza por `merchant_id` (FK real a `users`, rol
 * `merchant`) tanto en `shipments` como en `rates`, tal cual la sección 5 del
 * charter. No hay datos reales que migrar: ningún tenant real tenía todavía un
 * `user` con `role=merchant` (no existía como opción hasta la migración
 * anterior), así que no hay `merchant_code` que mapear a un `merchant_id` real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->foreignId('merchant_id')->nullable()->after('merchant_code')->constrained('users')->nullOnDelete();
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('merchant_code');
        });

        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique('rates_type_route_merchant_unique');
            $table->foreignId('merchant_id')->nullable()->after('merchant_code')->constrained('users')->nullOnDelete();
        });
        Schema::table('rates', function (Blueprint $table) {
            $table->dropColumn('merchant_code');
            $table->unique(['type', 'origin_city', 'destination_city', 'merchant_id'], 'rates_type_route_merchant_unique');
        });
    }

    public function down(): void
    {
        Schema::table('rates', function (Blueprint $table) {
            $table->dropUnique('rates_type_route_merchant_unique');
            $table->string('merchant_code', 50)->nullable()->after('type');
        });
        Schema::table('rates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merchant_id');
            $table->unique(['type', 'origin_city', 'destination_city', 'merchant_code'], 'rates_type_route_merchant_unique');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('merchant_code', 50)->nullable()->after('sender_address');
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merchant_id');
        });
    }
};
