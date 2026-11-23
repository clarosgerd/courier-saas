<?php

namespace Tests\Feature\StageWeb;

use App\Models\Branch;
use App\Models\Servicio;
use Illuminate\Support\Facades\Vite;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** StageWeb (F3) -- mini-sitio público de cada empresa, solo contenido real. */
class HomePageTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_muestra_la_marca_real_y_solo_los_servicios_visibles_para_el_cliente(): void
    {
        $tenant = $this->createTenant('test-stageweb-home');
        tenancy()->initialize($tenant);
        $tenant->update(['name' => 'Empresa Home Real']);

        Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express Visible', 'ambito' => 'NACIONAL', 'visible_cliente' => true, 'activo' => true]);
        Servicio::create(['codigo' => 'INT', 'nombre' => 'Interno Oculto', 'ambito' => 'NACIONAL', 'visible_cliente' => false, 'activo' => true]);
        Branch::create(['name' => 'Sucursal Real', 'city' => 'Santa Cruz', 'address' => 'Calle Real 100']);

        tenancy()->end();

        $response = $this->get('http://test-stageweb-home.courier-saas.test/');

        $response->assertOk()
            ->assertSee('Empresa Home Real')
            ->assertSee('Express Visible')
            ->assertSee('Sucursal Real')
            ->assertSee('Calle Real 100')
            ->assertDontSee('Interno Oculto');
    }

    public function test_sin_servicios_ni_sucursales_muestra_un_estado_vacio_en_vez_de_romperse(): void
    {
        $tenant = $this->createTenant('test-stageweb-vacio');
        tenancy()->end();

        $this->get('http://test-stageweb-vacio.courier-saas.test/')
            ->assertOk()
            ->assertSee('Todavía no hay servicios publicados')
            ->assertSee('Todavía no hay sucursales publicadas');
    }

    public function test_el_css_de_vite_se_sirve_desde_public_y_no_desde_el_storage_del_tenant(): void
    {
        $this->createTenant('test-stageweb-assets');
        tenancy()->end();

        // Forzar el build compilado aunque haya un `npm run dev` corriendo (public/hot).
        Vite::useHotFile(storage_path('framework/testing/sin-vite-dev.hot'));

        $this->get('http://test-stageweb-assets.courier-saas.test/')
            ->assertOk()
            ->assertSee('/build/assets/', false)
            ->assertDontSee('/tenancy/assets/', false);
    }

    public function test_una_empresa_suspendida_bloquea_tambien_su_sitio_publico(): void
    {
        $tenant = $this->createTenant('test-stageweb-suspendida');
        $tenant->update(['status' => 'suspended']);

        $this->get('http://test-stageweb-suspendida.courier-saas.test/')
            ->assertStatus(403);
    }
}
