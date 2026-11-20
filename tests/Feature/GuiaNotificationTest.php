<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Reemplaza ShipmentNotificationTest -- regresion del bug real del listener
 * duplicado (ver su comentario original). QUEUE_CONNECTION=sync en
 * phpunit.xml, asi que no hace falta queue:work.
 */
class GuiaNotificationTest extends TestCase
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

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $courier->id,
        ]);

        $this->assertSame(0, $courier->notifications()->count());

        $accion = new RecordGuiaEventoAction;
        $accion->handle($guia, ['estado' => 'REC']);

        $this->assertSame(
            1,
            $courier->notifications()->count(),
            'Un solo cambio de estado no debe generar mas de 1 notificacion (ver bug del listener duplicado).',
        );

        $notification = $courier->notifications()->first();
        $this->assertSame($guia->numero, $notification->data['numero']);
        $this->assertSame('REC', $notification->data['estado']);

        // "Paquete en camino" (RUT) en la matriz del charter (T20) NO va a la
        // bandeja (database) del mensajero -- solo broadcast+mail. No es el bug
        // del listener duplicado volviendo: es a proposito, sigue en 1.
        $accion->handle($guia, ['estado' => 'RUT']);
        $this->assertSame(1, $courier->notifications()->count());

        // "Entregado" (ENT) si vuelve a ir a la bandeja (los 3 canales) -- sube a 2, no a 3.
        $accion->handle($guia, ['estado' => 'ENT']);
        $this->assertSame(2, $courier->notifications()->count());
    }
}
