<?php

namespace Tests\Feature;

use App\Models\Shipment;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T45 del plan: sync offline-first (Idempotency-Key) + POD + GPS.
 * Regresión de 2 bugs reales encontrados verificando contra infraestructura
 * real (no los agarró ningún test hasta probar con datos de verdad):
 * 1. Sin un hook que lo estampe, `delivered_at` quedaba NULL al marcar
 *    'delivered' por este endpoint -- CreateSettlementAction (T22) filtra
 *    por esa columna, la guía nunca entraba a ninguna liquidación.
 * 2. `events()->latest('id')->first()` no pisaba el `oldest()` por defecto
 *    de la relación (dos ORDER BY compitiendo) -- con eventos de distinto
 *    segundo, devolvía el evento MÁS VIEJO, y la nota/POD terminaban en la
 *    fila equivocada.
 */
class ShipmentSyncTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(string $trackingNumber, int $courierId): Shipment
    {
        return Shipment::create([
            'tracking_number' => $trackingNumber,
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $courierId,
        ]);
    }

    public function test_marcar_entregado_estampa_delivered_at_y_guarda_pod_en_el_evento_correcto(): void
    {
        $tenant = $this->createTenant('test-sync-pod');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-sync-pod.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $shipment = $this->crearGuia('TS-1', $mensajero->id);
        $this->assertNull($shipment->delivered_at);

        $this->actingAs($mensajero, 'sanctum');
        $this->postJson("http://test-sync-pod.courier-saas.test/api/shipments/{$shipment->id}/record-event", [
            'status' => 'delivered',
            'pod_photo_url' => 'https://cdn.example.com/pod.jpg',
            'lat' => -17.78, 'lng' => -63.18,
        ], ['Idempotency-Key' => 'pod-1'])->assertOk();

        $shipment->refresh();
        $this->assertSame('delivered', $shipment->status);
        $this->assertNotNull($shipment->delivered_at);

        $evento = $shipment->events()->reorder('id', 'desc')->first();
        $this->assertSame('delivered', $evento->status);
        $this->assertSame('https://cdn.example.com/pod.jpg', $evento->pod_photo_url);
        $this->assertSame(-17.78, (float) $evento->lat);

        // El evento "Guía creada" original no se tocó.
        $this->assertNull($shipment->events()->oldest()->first()->pod_photo_url);
    }

    public function test_reintentar_con_la_misma_idempotency_key_no_duplica_el_evento(): void
    {
        $tenant = $this->createTenant('test-sync-idem');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-sync-idem.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $shipment = $this->crearGuia('TS-2', $mensajero->id);

        $this->actingAs($mensajero, 'sanctum');
        $payload = ['status' => 'picked_up', 'note' => 'recogido en bodega'];

        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$shipment->id}/record-event", $payload, ['Idempotency-Key' => 'retry-1'])
            ->assertOk();
        $this->assertSame(2, $shipment->events()->count()); // creada + picked_up

        // Mismo request, misma key -- el reintento típico de una app offline-first.
        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$shipment->id}/record-event", $payload, ['Idempotency-Key' => 'retry-1'])
            ->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame(2, $shipment->events()->count(), 'El reintento con la misma key no debe crear un segundo evento.');

        // Misma key, datos DISTINTOS -- mal uso del cliente, no una repetición legítima.
        $this->postJson("http://test-sync-idem.courier-saas.test/api/shipments/{$shipment->id}/record-event", ['status' => 'in_transit'], ['Idempotency-Key' => 'retry-1'])
            ->assertStatus(409);
    }

    public function test_un_mensajero_no_puede_actualizar_la_guia_de_otro_mensajero(): void
    {
        $tenant = $this->createTenant('test-sync-ajeno');
        tenancy()->initialize($tenant);

        $dueño = User::create(['name' => 'D', 'email' => 'd@test-sync-ajeno.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $otro = User::create(['name' => 'O', 'email' => 'o@test-sync-ajeno.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $shipment = $this->crearGuia('TS-3', $dueño->id);

        $this->actingAs($otro, 'sanctum');
        $this->postJson("http://test-sync-ajeno.courier-saas.test/api/shipments/{$shipment->id}/record-event", [
            'status' => 'delivered',
        ], ['Idempotency-Key' => 'ajeno-1'])->assertStatus(422);

        $this->assertSame('pending', $shipment->refresh()->status);
    }
}
