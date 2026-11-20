<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Jobs\GenerateGuiaLabel;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Reemplaza ShipmentLabelTest (T21): etiqueta PDF térmica con QR, generada en cola. */
class GuiaLabelTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_crear_una_guia_genera_un_pdf_real_con_el_qr_del_codigo_de_pieza(): void
    {
        $tenant = $this->createTenant('test-label-gen');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'payment_type' => 'cod', 'cod_amount' => 85.50,
        ]);

        // QUEUE_CONNECTION=sync en phpunit.xml -- el job ya corrio inline.
        $guia->refresh();
        $this->assertNotNull($guia->label_path);
        $this->assertNotNull($guia->label_generated_at);

        $pdf = Storage::disk('local')->get($guia->label_path);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1000, strlen($pdf), 'Un PDF con el QR embebido no deberia pesar casi nada -- señal de que el QR no se embebio.');

        Storage::disk('local')->delete($guia->label_path);
    }

    public function test_el_endpoint_devuelve_202_mientras_el_job_no_corrio_y_200_con_el_pdf_una_vez_generado(): void
    {
        $tenant = $this->createTenant('test-label-endpoint');
        tenancy()->initialize($tenant);

        $admin = User::create(['name' => 'A', 'email' => 'a@test-label-endpoint.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-label-endpoint.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);

        Queue::fake([GenerateGuiaLabel::class]);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        Queue::assertPushed(GenerateGuiaLabel::class);

        $this->actingAs($admin, 'sanctum');
        tenancy()->end();

        $adminToken = $this->postJson('http://test-label-endpoint.courier-saas.test/api/login', [
            'email' => 'a@test-label-endpoint.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$guia->id}/label")
            ->assertStatus(202);

        // Ahora corre el job de verdad (sin el fake) y el endpoint pasa a 200.
        tenancy()->initialize($tenant);
        (new GenerateGuiaLabel($guia->fresh()))->handle();
        $labelPath = $guia->refresh()->label_path;
        tenancy()->end();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$guia->id}/label")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        Auth::forgetGuards();
        $mensajeroToken = $this->postJson('http://test-label-endpoint.courier-saas.test/api/login', [
            'email' => 'm@test-label-endpoint.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->getJson("http://test-label-endpoint.courier-saas.test/api/shipments/{$guia->id}/label")
            ->assertForbidden();

        tenancy()->initialize($tenant);
        Storage::disk('local')->delete($labelPath);
        tenancy()->end();
    }
}
