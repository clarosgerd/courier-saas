<?php

namespace Tests\Feature;

use App\Actions\AddGuiaToManifestAction;
use App\Actions\CreateGuiaAction;
use App\Actions\CreateManifestAction;
use App\Actions\DispatchManifestAction;
use App\Actions\ReceiveManifestAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Guia;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T19 del plan: manifiestos interdepartamentales y bodega (fase 2b: retyped a Guia). */
class ManifestLifecycleTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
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

        $interdepto = $this->crearGuia('Santa Cruz', 'La Paz');
        $local = $this->crearGuia('Santa Cruz', 'Santa Cruz');

        (new AddGuiaToManifestAction)->handle($manifest, $interdepto);
        $this->assertSame(1, $manifest->guias()->count());

        $this->expectException(ValidationException::class);
        try {
            (new AddGuiaToManifestAction)->handle($manifest, $local);
        } finally {
            $this->assertSame(1, $manifest->guias()->count(), 'La guia con ruta distinta no debe haber entrado');
        }
    }

    public function test_despachar_pasa_las_guias_a_despachado_y_recibir_no_les_toca_el_estado(): void
    {
        $tenant = $this->createTenant('test-manifest-dispatch');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-manifest-dispatch.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        $this->actingAs($despachador, 'sanctum');

        $manifest = (new CreateManifestAction)->handle([
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
            'origin_department' => 'Santa Cruz', 'destination_department' => 'La Paz',
        ]);
        $guia = $this->crearGuia('Santa Cruz', 'La Paz');
        (new AddGuiaToManifestAction)->handle($manifest, $guia);

        (new DispatchManifestAction)->handle($manifest, new RecordGuiaEventoAction);
        $this->assertSame('in_transit', $manifest->refresh()->status);
        $this->assertNotNull($manifest->dispatched_at);
        $this->assertSame('DES', $guia->refresh()->estado);

        (new ReceiveManifestAction)->handle($manifest);
        $this->assertSame('delivered', $manifest->refresh()->status);
        $this->assertNotNull($manifest->received_at);
        // Llegar a la bodega de destino no es lo mismo que entregarse al
        // destinatario final -- el estado de la guia no se toca.
        $this->assertSame('DES', $guia->refresh()->estado);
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
        (new DispatchManifestAction)->handle($manifest, new RecordGuiaEventoAction);
    }

    private function crearGuia(string $originCity, string $destinationCity): Guia
    {
        return (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => (string) random_int(10000000, 99999999), 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => $originCity, 'destination_city' => $destinationCity,
        ]);
    }
}
