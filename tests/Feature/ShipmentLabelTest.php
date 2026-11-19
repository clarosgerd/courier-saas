<?php

namespace Tests\Feature;

use App\Jobs\GenerateShipmentLabel;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T21 del plan: etiqueta PDF térmica con QR, generada en cola. */
class ShipmentLabelTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_crear_una_guia_genera_un_pdf_real_con_el_qr_del_tracking_number(): void
    {
        $tenant = $this->createTenant('test-label-gen');
        tenancy()->initialize($tenant);

        $shipment = Shipment::create([
            'tracking_number' => 'TLABEL-1',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'cod_amount' => 85.50,
        ]);

        // QUEUE_CONNECTION=sync en phpunit.xml -- el job ya corrio inline.
        $shipment->refresh();
        $this->assertSame('labels/TLABEL-1.pdf', $shipment->label_path);
        $this->assertNotNull($shipment->label_generated_at);

        $pdf = Storage::disk('local')->get($shipment->label_path);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf), 'Un PDF con el QR embebido no deberia pesar casi nada -- señal de que el QR no se embebio.');

        Storage::disk('local')->delete($shipment->label_path);
    }

    public function test_el_endpoint_devuelve_202_mientras_el_job_no_corrio_y_200_con_el_pdf_una_vez_generado(): void
    {
        $tenant = $this->createTenant('test-label-endpoint');
        tenancy()->initialize($tenant);

        $admin = User::create(['name' => 'A', 'email' => 'a@test-label-endpoint.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-label-endpoint.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);

        Queue::fake([GenerateShipmentLabel::class]);

        $shipment = Shipment::create([
            'tracking_number' => 'TLABEL-2',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        Queue::assertPushed(GenerateShipmentLabel::class);

        $this->actingAs($admin, 'sanctum');
        tenancy()->end();

        $adminToken = $this->postJson('http://test-label-endpoint.courier-saas.test/api/login', [
            'email' => 'a@test-label-endpoint.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$shipment->id}/label")
            ->assertStatus(202);

        // Ahora corre el job de verdad (sin el fake) y el endpoint pasa a 200.
        tenancy()->initialize($tenant);
        (new GenerateShipmentLabel($shipment->fresh()))->handle();
        tenancy()->end();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$shipment->id}/label")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        Auth::forgetGuards();
        $mensajeroToken = $this->postJson('http://test-label-endpoint.courier-saas.test/api/login', [
            'email' => 'm@test-label-endpoint.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$shipment->id}/label")
            ->assertForbidden();

        tenancy()->initialize($tenant);
        Storage::disk('local')->delete("labels/{$shipment->tracking_number}.pdf");
        tenancy()->end();
    }
}
