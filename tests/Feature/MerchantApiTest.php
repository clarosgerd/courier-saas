<?php

namespace Tests\Feature;

use App\Models\BulkUploadLog;
use App\Models\NotificationLog;
use App\Models\Rate;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T62 del plan: API para comercios (role=merchant, retrofit del hallazgo de
 * T05 -- el charter modela un comercio como user real, no como merchant_code
 * de texto libre).
 */
class MerchantApiTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_un_comercio_crea_guias_propias_y_no_ve_las_de_otro_comercio(): void
    {
        $tenant = $this->createTenant('test-merchant-isolation');
        tenancy()->initialize($tenant);

        $comercioA = User::create(['name' => 'A', 'email' => 'a@test-merchant-isolation.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        $comercioB = User::create(['name' => 'B', 'email' => 'b@test-merchant-isolation.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        Shipment::create([
            'tracking_number' => 'TM-AJENA', 'merchant_id' => $comercioB->id,
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $this->actingAs($comercioA, 'sanctum');
        tenancy()->end();

        $token = $this->postJson('http://test-merchant-isolation.courier-saas.test/api/login', [
            'email' => 'a@test-merchant-isolation.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://test-merchant-isolation.courier-saas.test/api/merchant/shipments', [
                'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
                'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            ])->assertCreated();

        $respuesta = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://test-merchant-isolation.courier-saas.test/api/merchant/shipments')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $respuesta, 'El comercio A solo debe ver su propia guía, nunca la de B.');
        $this->assertNotSame('TM-AJENA', $respuesta[0]['tracking_number']);
    }

    public function test_api_keys_se_crean_listan_y_revocan(): void
    {
        $tenant = $this->createTenant('test-merchant-keys');
        tenancy()->initialize($tenant);

        $comercio = User::create(['name' => 'M', 'email' => 'm@test-merchant-keys.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        $this->actingAs($comercio, 'sanctum');
        tenancy()->end();

        $loginToken = $this->postJson('http://test-merchant-keys.courier-saas.test/api/login', [
            'email' => 'm@test-merchant-keys.test', 'password' => 'x',
        ])->json('token');

        $nuevaKey = $this->withHeader('Authorization', "Bearer {$loginToken}")
            ->postJson('http://test-merchant-keys.courier-saas.test/api/merchant/api-keys', ['name' => 'tienda-shopify'])
            ->assertCreated()
            ->json('data');

        $this->assertArrayHasKey('token', $nuevaKey);

        $listado = $this->withHeader('Authorization', "Bearer {$loginToken}")
            ->getJson('http://test-merchant-keys.courier-saas.test/api/merchant/api-keys')
            ->assertOk()->json('data');
        $this->assertCount(2, $listado); // la del login + la nueva.

        $this->withHeader('Authorization', "Bearer {$loginToken}")
            ->deleteJson("http://test-merchant-keys.courier-saas.test/api/merchant/api-keys/{$nuevaKey['id']}")
            ->assertOk();

        $this->assertCount(1, $comercio->tokens()->get());
    }

    public function test_carga_masiva_crea_filas_validas_y_reporta_las_que_fallan(): void
    {
        $tenant = $this->createTenant('test-merchant-bulk');
        tenancy()->initialize($tenant);

        $comercio = User::create(['name' => 'M', 'email' => 'm@test-merchant-bulk.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        $this->actingAs($comercio, 'sanctum');
        tenancy()->end();

        $token = $this->postJson('http://test-merchant-bulk.courier-saas.test/api/login', [
            'email' => 'm@test-merchant-bulk.test', 'password' => 'x',
        ])->json('token');

        $csv = "sender_name,sender_phone,sender_address,recipient_name,recipient_phone,recipient_address,origin_city,destination_city,cod_amount\n"
            ."T,1,a,Cliente1,2,b,Santa Cruz,Santa Cruz,50\n"
            .",1,a,Cliente2,2,b,Santa Cruz,Santa Cruz,30\n"; // fila 2 sin sender_name -- invalida a proposito.
        $archivo = UploadedFile::fake()->createWithContent('guias.csv', $csv);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->post('http://test-merchant-bulk.courier-saas.test/api/merchant/shipments/bulk', ['file' => $archivo])
            ->assertStatus(202);

        tenancy()->initialize($tenant);
        $this->assertSame(1, Shipment::where('merchant_id', $comercio->id)->count());
        $log = BulkUploadLog::where('merchant_id', $comercio->id)->first();
        $this->assertSame(2, $log->total_rows);
        $this->assertSame(1, $log->success_count);
        $this->assertCount(1, $log->errors);
        tenancy()->end();
    }

    public function test_estado_de_cuenta_suma_solo_las_guias_cod_del_propio_comercio(): void
    {
        $tenant = $this->createTenant('test-merchant-cuenta');
        tenancy()->initialize($tenant);

        $comercio = User::create(['name' => 'M', 'email' => 'm@test-merchant-cuenta.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        Shipment::create(['tracking_number' => 'TC-1', 'merchant_id' => $comercio->id, 'cod_amount' => 50, 'status' => 'delivered', 'delivered_at' => now(), ...$this->datosBase()]);
        Shipment::create(['tracking_number' => 'TC-2', 'merchant_id' => $comercio->id, 'cod_amount' => 30, 'status' => 'in_transit', ...$this->datosBase()]);

        $this->actingAs($comercio, 'sanctum');
        tenancy()->end();

        $token = $this->postJson('http://test-merchant-cuenta.courier-saas.test/api/login', [
            'email' => 'm@test-merchant-cuenta.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://test-merchant-cuenta.courier-saas.test/api/merchant/account-statement')
            ->assertOk()
            ->assertJson(['data' => [
                'total_guias' => 2, 'entregadas' => 1, 'en_transito' => 1,
                'cod_recaudado' => '50.00', 'cod_pendiente' => '30.00',
            ]]);
    }

    public function test_un_cambio_de_estado_dispara_el_webhook_del_comercio_y_lo_deja_en_notification_logs(): void
    {
        Http::fake(['https://tienda.example.com/webhook' => Http::response('ok', 200)]);

        $tenant = $this->createTenant('test-merchant-webhook');
        tenancy()->initialize($tenant);

        $comercio = User::create([
            'name' => 'M', 'email' => 'm@test-merchant-webhook.test', 'password' => bcrypt('x'),
            'role' => 'merchant', 'webhook_url' => 'https://tienda.example.com/webhook',
        ]);
        $shipment = Shipment::create(['tracking_number' => 'TW-1', 'merchant_id' => $comercio->id, ...$this->datosBase()]);

        $shipment->update(['status' => 'in_transit']);

        Http::assertSent(fn ($request) => $request->url() === 'https://tienda.example.com/webhook'
            && $request['tracking_number'] === 'TW-1' && $request['status'] === 'in_transit');

        $log = NotificationLog::where('channel', 'webhook')->first();
        $this->assertSame('sent', $log->status);
        $this->assertSame('https://tienda.example.com/webhook', $log->recipient);
    }

    public function test_tarifa_plana_sigue_funcionando_con_merchant_id_tras_el_retrofit(): void
    {
        $tenant = $this->createTenant('test-merchant-rate');
        tenancy()->initialize($tenant);

        $comercio = User::create(['name' => 'M', 'email' => 'm@test-merchant-rate.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        Rate::create(['type' => 'flat', 'merchant_id' => $comercio->id, 'price' => 9.99]);

        $shipment = Shipment::create(['tracking_number' => 'TR-1', 'merchant_id' => $comercio->id, ...$this->datosBase()]);

        $this->assertSame('9.99', $shipment->shipping_fee);
    }

    private function datosBase(): array
    {
        return [
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ];
    }
}
