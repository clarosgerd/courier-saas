<?php

namespace Tests\Feature;

use App\Models\Guia;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T67 del plan: integración Shopify/WooCommerce -- un pedido de tienda genera
 * la guía automáticamente. Fase 2b: retyped a Guia (idempotencia vía
 * guia.external_platform/external_order_id).
 */
class StoreWebhookTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function firmar(string $cuerpo, string $secret): string
    {
        return base64_encode(hash_hmac('sha256', $cuerpo, $secret, true));
    }

    public function test_un_pedido_shopify_real_crea_la_guia_y_un_reintento_no_la_duplica(): void
    {
        $tenant = $this->createTenant('test-webhook-shopify');
        tenancy()->initialize($tenant);

        $comercio = User::create([
            'name' => 'Tienda', 'email' => 'tienda@test-webhook-shopify.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_token' => 'token-shopify-test',
            'shopify_webhook_secret' => 'secreto', 'pickup_city' => 'Santa Cruz', 'pickup_address' => 'Av 1',
        ]);
        tenancy()->end();

        $cuerpo = json_encode([
            'id' => 123456,
            'financial_status' => 'pending',
            'total_price' => '150.00',
            'shipping_address' => ['first_name' => 'Juan', 'last_name' => 'Perez', 'address1' => 'Calle X', 'city' => 'La Paz', 'phone' => '7000'],
        ]);
        $firma = $this->firmar($cuerpo, 'secreto');

        $respuesta = $this->call('POST', 'http://test-webhook-shopify.courier-saas.test/api/webhooks/shopify/token-shopify-test', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_Shopify_Hmac_Sha256' => $firma,
        ], $cuerpo);

        $respuesta->assertCreated();
        $codigo = $respuesta->json('data.codigo');

        tenancy()->initialize($tenant);
        $this->assertSame(1, Guia::where('external_order_id', '123456')->count());
        $guia = Guia::where('external_order_id', '123456')->first();
        $this->assertSame('Juan Perez', $guia->destinatario['nombre']);
        $this->assertSame('La Paz', $guia->ciudadDestino->nombre);
        $this->assertSame('COD', $guia->modalidad_pago);
        $this->assertSame('150.00', $guia->monto_cod);
        tenancy()->end();

        // Mismo pedido, mismo request -- lo que Shopify manda si no recibió 2xx a tiempo.
        $reintento = $this->call('POST', 'http://test-webhook-shopify.courier-saas.test/api/webhooks/shopify/token-shopify-test', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_Shopify_Hmac_Sha256' => $firma,
        ], $cuerpo);

        $reintento->assertCreated();
        $this->assertSame($codigo, $reintento->json('data.codigo'));

        tenancy()->initialize($tenant);
        $this->assertSame(1, Guia::where('external_order_id', '123456')->count(), 'El reintento no debe crear una segunda guía.');
    }

    public function test_un_pedido_pagado_se_crea_como_prepagado_sin_cod(): void
    {
        $tenant = $this->createTenant('test-webhook-prepaid');
        tenancy()->initialize($tenant);
        User::create([
            'name' => 'T', 'email' => 't@test-webhook-prepaid.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_token' => 'token-prepaid', 'shopify_webhook_secret' => 's',
            'pickup_city' => 'Santa Cruz', 'pickup_address' => 'Av 1',
        ]);
        tenancy()->end();

        $cuerpo = json_encode(['id' => 999, 'financial_status' => 'paid', 'total_price' => '80.00', 'shipping_address' => ['first_name' => 'A', 'city' => 'Cochabamba', 'address1' => 'X']]);
        $this->call('POST', 'http://test-webhook-prepaid.courier-saas.test/api/webhooks/shopify/token-prepaid', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_Shopify_Hmac_Sha256' => $this->firmar($cuerpo, 's'),
        ], $cuerpo)->assertCreated();

        tenancy()->initialize($tenant);
        $guia = Guia::where('external_order_id', '999')->first();
        $this->assertSame('PREPAGO', $guia->modalidad_pago);
        $this->assertSame('0.00', $guia->monto_cod);
    }

    public function test_firma_invalida_se_rechaza(): void
    {
        $tenant = $this->createTenant('test-webhook-firma');
        tenancy()->initialize($tenant);
        User::create([
            'name' => 'T', 'email' => 't@test-webhook-firma.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_token' => 'token-firma', 'shopify_webhook_secret' => 'correcto',
            'pickup_city' => 'Santa Cruz', 'pickup_address' => 'Av 1',
        ]);
        tenancy()->end();

        $cuerpo = json_encode(['id' => 1, 'shipping_address' => ['first_name' => 'A', 'city' => 'X', 'address1' => 'Y']]);

        $this->call('POST', 'http://test-webhook-firma.courier-saas.test/api/webhooks/shopify/token-firma', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_Shopify_Hmac_Sha256' => 'firma-trucha',
        ], $cuerpo)->assertStatus(401);

        tenancy()->initialize($tenant);
        $this->assertSame(0, Guia::count());
    }

    public function test_sin_pickup_configurado_se_rechaza_sin_crear_nada(): void
    {
        $tenant = $this->createTenant('test-webhook-sinpickup');
        tenancy()->initialize($tenant);
        User::create([
            'name' => 'T', 'email' => 't@test-webhook-sinpickup.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_token' => 'token-sinpickup', 'shopify_webhook_secret' => 's',
        ]);
        tenancy()->end();

        $cuerpo = json_encode(['id' => 1, 'shipping_address' => ['first_name' => 'A', 'city' => 'X', 'address1' => 'Y']]);
        $this->call('POST', 'http://test-webhook-sinpickup.courier-saas.test/api/webhooks/shopify/token-sinpickup', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_Shopify_Hmac_Sha256' => $this->firmar($cuerpo, 's'),
        ], $cuerpo)->assertStatus(422);

        tenancy()->initialize($tenant);
        $this->assertSame(0, Guia::count());
    }

    public function test_un_pedido_woocommerce_real_crea_la_guia(): void
    {
        $tenant = $this->createTenant('test-webhook-woo');
        tenancy()->initialize($tenant);
        User::create([
            'name' => 'T', 'email' => 't@test-webhook-woo.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_token' => 'token-woo', 'woocommerce_webhook_secret' => 'secreto-woo',
            'pickup_city' => 'Santa Cruz', 'pickup_address' => 'Av 1',
        ]);
        tenancy()->end();

        $cuerpo = json_encode([
            'id' => 727, 'status' => 'processing', 'total' => '45.00',
            'billing' => ['first_name' => 'Pedro', 'last_name' => 'Gomez', 'phone' => '7', 'address_1' => 'Calle Woo', 'city' => 'Santa Cruz'],
        ]);

        $this->call('POST', 'http://test-webhook-woo.courier-saas.test/api/webhooks/woocommerce/token-woo', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WC_Webhook_Signature' => $this->firmar($cuerpo, 'secreto-woo'),
        ], $cuerpo)->assertCreated();

        tenancy()->initialize($tenant);
        $guia = Guia::where('external_order_id', '727')->first();
        $this->assertSame('Pedro Gomez', $guia->destinatario['nombre']);
        $this->assertSame('woocommerce', $guia->external_platform);
    }

    public function test_configurar_integraciones_genera_el_webhook_token_una_sola_vez(): void
    {
        $tenant = $this->createTenant('test-integrations');
        tenancy()->initialize($tenant);
        $comercio = User::create(['name' => 'M', 'email' => 'm@test-integrations.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        $this->actingAs($comercio, 'sanctum');
        tenancy()->end();

        $token = $this->postJson('http://test-integrations.courier-saas.test/api/login', ['email' => 'm@test-integrations.test', 'password' => 'x'])->json('token');

        $primero = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson('http://test-integrations.courier-saas.test/api/merchant/integrations', ['pickup_city' => 'Santa Cruz'])
            ->assertOk()->json('data');
        $this->assertStringContainsString('/api/webhooks/shopify/', $primero['shopify_webhook_url']);

        $segundo = $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson('http://test-integrations.courier-saas.test/api/merchant/integrations', ['pickup_address' => 'Av 2'])
            ->assertOk()->json('data');

        $this->assertSame($primero['shopify_webhook_url'], $segundo['shopify_webhook_url'], 'El webhook_token no debe cambiar en una segunda configuración.');
    }
}
