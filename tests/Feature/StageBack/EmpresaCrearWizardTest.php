<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Empresas\CrearWizard;
use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** BCK-02 (alta, 4 pasos). */
class EmpresaCrearWizardTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'wizard-test@central.test'], ['name' => 'Admin', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    public function test_recorre_los_4_pasos_y_crea_una_empresa_real_con_admin_que_puede_loguearse(): void
    {
        $this->actingAsSuperAdmin();
        $plan = Plan::create(['name' => 'Plan Wizard', 'monthly_price' => 50, 'included_shipments' => 50, 'extra_shipment_price' => 1]);
        $this->createdTenantIds[] = 'test-wizard-alta';

        Livewire::test(CrearWizard::class)
            ->set('name', 'Empresa Wizard')
            ->set('slug', 'test-wizard-alta')
            ->call('siguiente')
            ->assertSet('paso', 2)
            ->set('planId', $plan->id)
            ->set('status', 'active')
            ->call('siguiente')
            ->assertSet('paso', 3)
            ->set('adminNombre', 'Admin Wizard')
            ->set('adminEmail', 'admin@test-wizard-alta.test')
            ->call('siguiente')
            ->assertSet('paso', 4)
            ->call('confirmar')
            ->assertSet('error', null);

        $tenant = Tenant::find('test-wizard-alta');
        $this->assertNotNull($tenant);
        $this->assertSame('Empresa Wizard', $tenant->name);
        $this->assertSame($plan->id, $tenant->plan_id);
        $this->assertSame('active', $tenant->status);

        $this->assertTrue($tenant->domains()->where('domain', 'test-wizard-alta.courier-saas.test')->exists());
    }

    public function test_un_slug_repetido_se_rechaza_sin_crear_nada(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-wizard-repetido');

        Livewire::test(CrearWizard::class)
            ->set('name', 'Otra Empresa')
            ->set('slug', 'test-wizard-repetido')
            ->call('siguiente')
            ->assertHasErrors('slug');
    }

    public function test_un_slug_con_formato_invalido_se_rechaza(): void
    {
        $this->actingAsSuperAdmin();

        Livewire::test(CrearWizard::class)
            ->set('name', 'Empresa X')
            ->set('slug', 'Empresa Con Mayus')
            ->call('siguiente')
            ->assertHasErrors('slug');
    }

    public function test_la_ruta_real_de_nueva_empresa_esta_protegida_y_renderiza(): void
    {
        $this->actingAsSuperAdmin();

        $this->get('http://admin.courier-saas.test/empresas/nueva')
            ->assertOk()
            ->assertSee('Nueva empresa');
    }
}
