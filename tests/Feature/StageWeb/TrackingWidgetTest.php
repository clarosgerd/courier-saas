<?php

namespace Tests\Feature\StageWeb;

use App\Actions\CreateGuiaAction;
use App\Livewire\StageWeb\TrackingWidget;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Isla reactiva de StageWeb -- misma lógica que PublicController::tracking(), sin HTTP interno. */
class TrackingWidgetTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_rastrea_una_guia_real_con_el_nombre_abreviado(): void
    {
        $tenant = $this->createTenant('test-stageweb-tracking');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'Juan', 'sender_phone' => '70000000', 'sender_address' => 'x',
            'recipient_name' => 'Ana Fernandez', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $numero = $guia->numero;

        Livewire::test(TrackingWidget::class)
            ->set('numero', (string) $numero)
            ->call('rastrear')
            ->assertSet('error', null)
            ->assertSet('resultado.recipient_name', 'Ana F.');

        tenancy()->end();
    }

    public function test_un_numero_vacio_o_inexistente_muestra_el_error_sin_romperse(): void
    {
        $tenant = $this->createTenant('test-stageweb-tracking-vacio');
        tenancy()->initialize($tenant);

        Livewire::test(TrackingWidget::class)
            ->call('rastrear')
            ->assertSet('error', 'Ingresá un número de guía o de pieza.');

        Livewire::test(TrackingWidget::class)
            ->set('numero', '999999')
            ->call('rastrear')
            ->assertSet('error', 'No se encontró ninguna guía o pieza con ese número.');

        tenancy()->end();
    }
}
