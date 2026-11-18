<?php

namespace Tests\Feature;

use App\Actions\CreateShipmentAction;
use App\Models\ShipmentEvent;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T18 del plan: ciclo de vida completo de la guia. */
class CreateShipmentActionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_genera_tracking_number_unico_y_registra_el_primer_evento(): void
    {
        $tenant = $this->createTenant('test-shipment-action');
        tenancy()->initialize($tenant);

        $shipment = (new CreateShipmentAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $this->assertNotNull($shipment->tracking_number);
        $this->assertStringStartsWith('GU', $shipment->tracking_number);
        $this->assertSame('pending', $shipment->status);

        $this->assertSame(1, $shipment->events()->count());
        $this->assertSame('pending', $shipment->events()->first()->status);
        $this->assertSame('Guía creada', $shipment->events()->first()->note);

        // Un segundo llamado no puede repetir el mismo tracking_number por casualidad
        // (la verificacion real de unicidad esta en el loop del generador, pero esto
        // confirma que 2 guias reales nunca terminan con el mismo codigo).
        $otro = (new CreateShipmentAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $this->assertNotSame($shipment->tracking_number, $otro->tracking_number);

        tenancy()->end();
    }

    public function test_cada_cambio_de_estado_agrega_un_evento_al_historial_con_el_usuario_real(): void
    {
        $tenant = $this->createTenant('test-shipment-history');
        tenancy()->initialize($tenant);

        $user = User::create(['name' => 'Operador', 'email' => 'op@test-shipment-history.test', 'password' => bcrypt('x'), 'role' => 'operador']);
        $this->actingAs($user, 'sanctum');

        $shipment = (new CreateShipmentAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $shipment->update(['status' => 'picked_up']);
        $shipment->update(['status' => 'delivered']);

        $this->assertSame(3, $shipment->events()->count());
        $this->assertSame(['pending', 'picked_up', 'delivered'], $shipment->events()->pluck('status')->all());
        $this->assertTrue($shipment->events()->get()->every(fn (ShipmentEvent $e) => $e->caused_by_user_id === $user->id));

        tenancy()->end();
    }
}
