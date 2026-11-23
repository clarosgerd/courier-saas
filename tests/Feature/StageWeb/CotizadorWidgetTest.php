<?php

namespace Tests\Feature\StageWeb;

use App\Livewire\StageWeb\CotizadorWidget;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Isla reactiva de StageWeb -- misma lógica que PublicController::quote(), sin HTTP interno. */
class CotizadorWidgetTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_cotiza_con_la_tarifa_real_configurada(): void
    {
        $tenant = $this->createTenant('test-stageweb-cotizador');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'visible_cliente' => true, 'activo' => true]);
        $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ']);
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 20.00]);

        Livewire::test(CotizadorWidget::class)
            ->set('originCity', 'Santa Cruz')
            ->set('destinationCity', 'Santa Cruz')
            ->set('servicioId', $servicio->id)
            ->call('cotizar')
            ->assertSet('resultado.price', 20.0)
            ->assertSet('resultado.tiene_tarifa_configurada', true);

        tenancy()->end();
    }

    public function test_sin_tarifa_configurada_muestra_el_mensaje_sin_romperse(): void
    {
        $tenant = $this->createTenant('test-stageweb-cotizador-sin-tarifa');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'visible_cliente' => true, 'activo' => true]);

        Livewire::test(CotizadorWidget::class)
            ->set('originCity', 'Santa Cruz')
            ->set('destinationCity', 'La Paz')
            ->set('servicioId', $servicio->id)
            ->call('cotizar')
            ->assertSet('resultado.tiene_tarifa_configurada', false);

        tenancy()->end();
    }

    public function test_sin_elegir_servicio_pide_completarlo_sin_llamar_al_resolver(): void
    {
        $tenant = $this->createTenant('test-stageweb-cotizador-sin-servicio');
        tenancy()->initialize($tenant);

        Livewire::test(CotizadorWidget::class)
            ->set('originCity', 'Santa Cruz')
            ->set('destinationCity', 'La Paz')
            ->call('cotizar')
            ->assertSet('error', 'Completá origen, destino y el servicio.')
            ->assertSet('resultado', null);

        tenancy()->end();
    }
}
