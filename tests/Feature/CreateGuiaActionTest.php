<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\EventoTracking;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Reemplaza CreateShipmentActionTest (T18): ciclo de vida completo de la guía. */
class CreateGuiaActionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_genera_numero_unico_y_registra_el_primer_evento(): void
    {
        $tenant = $this->createTenant('test-guia-action');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $this->assertNotNull($guia->numero);
        $this->assertSame('PRE', $guia->estado); // canal por defecto WEB -> PRE, no REC

        $this->assertSame(1, $guia->eventos()->count());
        $this->assertSame('PRE', $guia->eventos()->first()->estado);
        $this->assertSame('Guía creada', $guia->eventos()->first()->descripcion);

        $otro = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $this->assertNotSame($guia->numero, $otro->numero);
    }

    public function test_cada_cambio_de_estado_agrega_un_evento_al_historial_con_el_usuario_real(): void
    {
        $tenant = $this->createTenant('test-guia-history');
        tenancy()->initialize($tenant);

        $user = User::create(['name' => 'Operador', 'email' => 'op@test-guia-history.test', 'password' => bcrypt('x'), 'role' => 'operador']);
        $this->actingAs($user, 'sanctum');

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $accion = new RecordGuiaEventoAction;
        $accion->handle($guia, ['estado' => 'REC']);
        $accion->handle($guia, ['estado' => 'ENT']);

        $this->assertSame(3, $guia->eventos()->count());
        $this->assertSame(['PRE', 'REC', 'ENT'], $guia->eventos()->pluck('estado')->all());
        $this->assertTrue($guia->eventos()->get()->every(fn (EventoTracking $e) => $e->user_id === $user->id));
    }
}
