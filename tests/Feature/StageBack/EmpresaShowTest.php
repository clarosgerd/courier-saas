<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Empresas\Show;
use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** BCK-02 -- ficha de empresa: editar, suspender/reactivar, historial. */
class EmpresaShowTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        // central_db_testing es compartida entre corridas -- sin esto, un `activity_log` viejo
        // de una corrida anterior con el mismo id de tenant puede empatar en created_at con el
        // de esta corrida y hacer que el test lea el registro equivocado.
        Activity::where('subject_type', Tenant::class)->whereIn('subject_id', $this->createdTenantIds)->delete();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'show-test@central.test'], ['name' => 'Admin', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    public function test_editar_actualiza_los_campos_permitidos_y_deja_auditoria(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-show-editar');
        $tenant->update(['name' => 'Nombre Original']);
        $plan = Plan::create(['name' => 'Plan Show', 'monthly_price' => 99, 'included_shipments' => 100, 'extra_shipment_price' => 1]);

        Livewire::test(Show::class, ['tenant' => $tenant])
            ->call('editar')
            ->set('name', 'Nombre Editado')
            ->set('planId', $plan->id)
            ->set('customDomain', 'www.editado.com')
            ->call('guardar')
            ->assertSet('editando', false);

        $tenant->refresh();
        $this->assertSame('Nombre Editado', $tenant->name);
        $this->assertSame($plan->id, $tenant->plan_id);
        $this->assertSame('www.editado.com', $tenant->custom_domain);

        // orderByDesc('id'), no latest() a secas -- esta prueba crea 2 activity_log para el
        // mismo tenant (el `update` de arriba y el de `guardar()`) que pueden empatar en
        // created_at al segundo; 'id' es el único orden que no depende del reloj.
        $log = Activity::forSubject($tenant)->orderByDesc('id')->first();
        $this->assertSame('Nombre Editado', $log->attribute_changes['attributes']['name']);
        $this->assertSame('Nombre Original', $log->attribute_changes['old']['name']);
    }

    public function test_suspender_y_reactivar_cambian_el_estado(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-show-estado');

        $component = Livewire::test(Show::class, ['tenant' => $tenant])
            ->call('suspender');

        $tenant->refresh();
        $this->assertSame('suspended', $tenant->status);

        $component->call('reactivar');
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
    }

    public function test_suspender_dos_veces_no_revienta_y_muestra_el_error(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-show-doble-suspender');
        $tenant->update(['status' => 'suspended']);

        Livewire::test(Show::class, ['tenant' => $tenant])
            ->call('suspender')
            ->assertSet('error', 'Esta empresa ya está suspendida.');
    }

    public function test_la_ruta_real_muestra_la_ficha(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-show-ruta');
        $tenant->update(['name' => 'Empresa Ruta Real']);

        $this->get("http://admin.courier-saas.test/empresas/{$tenant->id}")
            ->assertOk()
            ->assertSee('Empresa Ruta Real');
    }
}
