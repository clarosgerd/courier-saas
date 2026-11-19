<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T67 del plan: integración Shopify/WooCommerce -- "un pedido de tienda genera
 * la guía automáticamente". `webhook_token` identifica al comercio en la URL
 * del webhook (nunca su `id` real, para no dejarlo adivinable); los secrets
 * verifican que el webhook realmente vino de Shopify/WooCommerce (HMAC) y van
 * encriptados (cast en el modelo), igual criterio que `sin_credentials` de
 * `tenants` en T05. `pickup_address` es de dónde el mensajero recoge los
 * pedidos que entran por esta vía -- no existía ningún campo de dirección
 * propia del comercio todavía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('webhook_token')->nullable()->unique()->after('webhook_url');
            $table->text('shopify_webhook_secret')->nullable()->after('webhook_token');
            $table->text('woocommerce_webhook_secret')->nullable()->after('shopify_webhook_secret');
            $table->string('pickup_city', 100)->nullable()->after('woocommerce_webhook_secret');
            $table->text('pickup_address')->nullable()->after('pickup_city');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->string('external_platform', 20)->nullable()->after('merchant_id');
            $table->string('external_order_id')->nullable()->after('external_platform');
            $table->unique(['external_platform', 'external_order_id'], 'shipments_external_order_unique');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropUnique('shipments_external_order_unique');
            $table->dropColumn(['external_platform', 'external_order_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['webhook_token', 'shopify_webhook_secret', 'woocommerce_webhook_secret', 'pickup_city', 'pickup_address']);
        });
    }
};
