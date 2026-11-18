<?php

namespace Tests\Feature;

use App\Actions\AddShipmentToManifestAction;
use App\Actions\CreateManifestAction;
use App\Actions\CreateShipmentAction;
use App\Actions\DispatchManifestAction;
use App\Actions\ReceiveManifestAction;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T19 del plan: manifiestos interdepartamentales y bodega. */
class ManifestLifecycleTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        // Postgres no deja DROP DATABASE con una conexion abierta a ella -- a
        // diferencia de los otros test files, estos 3 tests no llamaban
        // tenancy()->end() explicito antes de terminar (bug real encontrado
        // corriendo esto por primera vez), asi que se cierra aca, siempre, antes
        // de borrar los tenants de prueba.
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_ciclo_de_vida_completo_de_un_manifiesto(): void
    {
        $tenant = $this->createTenant('test-manifest');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-manifest.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        $this->actingAs($despachador, 'sanctum');

        $manifest = (new CreateManifestAction)->handle([
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'origin_department' => 'Santa Cruz', 'destination_department' => 'La Paz',
        ]);
        $this->assertSame('open', $manifest->status);
        $this->assertStringStartsWith('MF', $manifest->code);

        $interdepto = $this->crearGuia('Santa Cruz', 'La Paz', 'Santa Cruz', 'La Paz');
        $local = $this->crearGuia('Santa Cruz', 'Santa Cruz', 'Santa Cruz', 'Santa Cruz');

        (new AddShipmentToManifestAction)->handle($manifest, $interdepto);
        $this->assertSame(1, $manifest->shipments()->count());

        $this->expectException(ValidationException::class);
        try {
            (new AddShipmentToManifestAction)->handle($manifest, $local);
        } finally {
            $this->assertSame(1, $manifest->shipments()->count(), 'La guia con ruta distinta no debe haber entrado');
        }
    }

    public function test_despachar_pasa_las_guias_a_in_transit_y_recibir_no_les_toca_el_status(): void
    {
        $tenant = $this->createTenant('test-manifest-dispatch');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-manifest-dispatch.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        $this->actingAs($despachador, 'sanctum');

        $manifest = (new CreateManifestAction)->handle([
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'origin_department' => 'Santa Cruz', 'destination_department' => 'La Paz',
        ]);
        $shipment = $this->crearGuia('Santa Cruz', 'La Paz', 'Santa Cruz', 'La Paz');
        (new AddShipmentToManifestAction)->handle($manifest, $shipment);

        (new DispatchManifestAction)->handle($manifest);
        $this->assertSame('in_transit', $manifest->refresh()->status);
        $this->assertNotNull($manifest->dispatched_at);
        $this->assertSame('in_transit', $shipment->refresh()->status);

        (new ReceiveManifestAction)->handle($manifest);
        $this->assertSame('delivered', $manifest->refresh()->status);
        $this->assertNotNull($manifest->received_at);
        // Llegar a la bodega de destino no es lo mismo que entregarse al
        // destinatario final -- el status de la guia no se toca.
        $this->assertSame('in_transit', $shipment->refresh()->status);
    }

    public function test_no_se_puede_despachar_un_manifiesto_vacio(): void
    {
        $tenant = $this->createTenant('test-manifest-empty');
        tenancy()->initialize($tenant);

        $manifest = (new CreateManifestAction)->handle([
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'origin_department' => 'Santa Cruz', 'destination_department' => 'La Paz',
        ]);

        $this->expectException(ValidationException::class);
        (new DispatchManifestAction)->handle($manifest);
    }

    private function crearGuia(string $originCity, string $destinationCity, string $originDept, string $destDept): Shipment
    {
        return (new CreateShipmentAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => $originCity, 'destination_city' => $destinationCity,
            'origin_department' => $originDept, 'destination_department' => $destDept,
        ]);
    }
}
