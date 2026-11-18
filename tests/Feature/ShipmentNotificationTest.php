<?php

namespace Tests\Feature;

use App\Models\Shipment;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Regresion del bug real encontrado en esta sesion: el listener quedo registrado
 * dos veces (a mano + auto-discovery de Laravel) y cada cambio de estado mandaba
 * la notificacion x2 por los 3 canales. QUEUE_CONNECTION=sync en phpunit.xml, asi
 * que no hace falta queue:work -- todo corre en el mismo request de test.
 */
class ShipmentNotificationTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_un_cambio_de_estado_manda_exactamente_una_notificacion(): void
    {
        $tenant = $this->createTenant('test-notif');
        tenancy()->initialize($tenant);

        $courier = User::create([
            'name' => 'Mensajero Test', 'email' => 'mensajero@test-notif.test',
            'password' => bcrypt('password'), 'role' => 'mensajero',
        ]);

        $shipment = Shipment::create([
            'tracking_number' => 'TEST-NOTIF-1',
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $courier->id,
        ]);

        $this->assertSame(0, $courier->notifications()->count());

        $shipment->update(['status' => 'picked_up']);

        $this->assertSame(
            1,
            $courier->notifications()->count(),
            'Un solo cambio de estado no debe generar mas de 1 notificacion (ver bug del listener duplicado).',
        );

        $notification = $courier->notifications()->first();
        $this->assertSame('TEST-NOTIF-1', $notification->data['tracking_number']);
        $this->assertSame('picked_up', $notification->data['status']);

        // "Paquete en camino" en la matriz del charter (T20) NO va a la bandeja
        // (database) del mensajero -- solo broadcast+mail. No es el bug del
        // listener duplicado volviendo: es a proposito, sigue en 1.
        $shipment->update(['status' => 'in_transit']);
        $this->assertSame(1, $courier->notifications()->count());

        // "Entregado" si vuelve a ir a la bandeja (los 3 canales) -- sube a 2, no a 3.
        $shipment->update(['status' => 'delivered']);
        $this->assertSame(2, $courier->notifications()->count());

        tenancy()->end();
    }
}
