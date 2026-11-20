<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Models\Guia;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Reemplaza ShipmentSyncTest (T45): sync offline-first (Idempotency-Key) + POD + GPS.
 */
class GuiaSyncTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(int $courierId): Guia
    {
        return (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $courierId,
        ]);
    }

    public function test_marcar_entregado_estampa_entregada_en_y_guarda_pod_en_el_evento_correcto(): void
    {
        $tenant = $this->createTenant('test-sync-pod');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-sync-pod.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuia($mensajero->id);
        $this->assertNull($guia->entregada_en);

        $this->actingAs($mensajero, 'sanctum');
        $this->postJson("http://test-sync-pod.courier-saas.test/api/shipments/{$guia->id}/record-event", [
            'estado' => 'ENT',
            'pod_photo_url' => 'https://cdn.example.com/pod.jpg',
            'lat' => -17.78, 'lng' => -63.18,
        ], ['Idempotency-Key' => 'pod-1'])->assertOk();

        $guia->refresh();
        $this->assertSame('ENT', $guia->estado);
        $this->assertNotNull($guia->entregada_en);

        $evento = $guia->eventos()->reorder('ocurrido_en', 'desc')->first();
        $this->assertSame('ENT', $evento->estado);
        $this->assertSame('https://cdn.example.com/pod.jpg', $evento->referencia['pod_photo_url']);

        // El evento "Guía creada" original no se tocó.
        $this->assertNull($guia->eventos()->oldest('ocurrido_en')->first()->referencia);
    }

    public function test_reintentar_con_la_misma_idempotency_key_no_duplica_el_evento(): void
    {
        $tenant = $this->createTenant('test-sync-idem');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-sync-idem.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuia($mensajero->id);

        $this->actingAs($mensajero, 'sanctum');
        $payload = ['estado' => 'REC', 'note' => 'recogido en bodega'];

        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$guia->id}/record-event", $payload, ['Idempotency-Key' => 'retry-1'])
            ->assertOk();
        $this->assertSame(2, $guia->eventos()->count()); // creada + REC

        // Mismo request, misma key -- el reintento típico de una app offline-first.
        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$guia->id}/record-event", $payload, ['Idempotency-Key' => 'retry-1'])
            ->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(2, $guia->eventos()->count(), 'El reintento con la misma key no debe crear un segundo evento.');

        // Misma key, datos DISTINTOS -- mal uso del cliente, no una repetición legítima.
        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$guia->id}/record-event", ['estado' => 'RUT'], ['Idempotency-Key' => 'retry-1'])
            ->assertStatus(409);
    }

    public function test_un_mensajero_no_puede_actualizar_la_guia_de_otro_mensajero(): void
    {
        $tenant = $this->createTenant('test-sync-ajeno');
        tenancy()->initialize($tenant);

        $dueño = User::create(['name' => 'D', 'email' => 'd@test-sync-ajeno.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $otro = User::create(['name' => 'O', 'email' => 'o@test-sync-ajeno.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuia($dueño->id);

        $this->actingAs($otro, 'sanctum');
        $this->postJson("http://test-sync-ajeno.courier-saas.test/api/shipments/{$guia->id}/record-event", [
            'estado' => 'ENT',
        ], ['Idempotency-Key' => 'ajeno-1'])->assertStatus(422);

        $this->assertSame('PRE', $guia->refresh()->estado);
    }
}
