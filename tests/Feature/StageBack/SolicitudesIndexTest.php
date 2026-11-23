<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Solicitudes\Index;
use App\Models\SolicitudEmpresa;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Aprobación/rechazo en StageBACK de las solicitudes del registro público. */
class SolicitudesIndexTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        SolicitudEmpresa::where('slug', 'like', 'test-solicitud-%')->delete();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'solicitudes-test@central.test'], ['name' => 'Admin Solicitudes', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    private function solicitud(string $slug): SolicitudEmpresa
    {
        return SolicitudEmpresa::create([
            'nombre_empresa' => 'Courier '.$slug, 'slug' => $slug,
            'contacto_nombre' => 'Ana Pérez', 'email' => "{$slug}@ejemplo.com",
        ]);
    }

    public function test_aprobar_crea_la_empresa_real_en_trial_con_su_admin(): void
    {
        $revisor = $this->actingAsSuperAdmin();
        $solicitud = $this->solicitud('test-solicitud-aprobar');
        $this->createdTenantIds[] = 'test-solicitud-aprobar';

        $componente = Livewire::test(Index::class)
            ->call('aprobar', $solicitud->id)
            ->assertSet('error', null)
            ->assertSee('test-solicitud-aprobar.courier-saas.test');

        $tenant = Tenant::findOrFail('test-solicitud-aprobar');
        $this->assertSame('trial', $tenant->status);
        $this->assertTrue($tenant->domains()->where('domain', 'test-solicitud-aprobar.courier-saas.test')->exists());

        $solicitud->refresh();
        $this->assertSame('aprobada', $solicitud->estado);
        $this->assertSame($tenant->id, $solicitud->tenant_id);
        $this->assertSame($revisor->id, $solicitud->revisado_por);

        $password = $componente->get('aprobada')['password_temporal'];
        tenancy()->initialize($tenant);
        $admin = User::where('email', 'test-solicitud-aprobar@ejemplo.com')->firstOrFail();
        $this->assertTrue(Hash::check($password, $admin->password));
    }

    public function test_si_el_subdominio_se_ocupo_mientras_esperaba_no_crea_nada_y_avisa(): void
    {
        $this->actingAsSuperAdmin();
        $this->createTenant('test-solicitud-choque');
        tenancy()->end();
        $solicitud = $this->solicitud('test-solicitud-choque');

        Livewire::test(Index::class)
            ->call('aprobar', $solicitud->id)
            ->assertSet('error', 'Ese identificador ya lo usa otra empresa.');

        $this->assertSame('pendiente', $solicitud->refresh()->estado);
    }

    public function test_rechazar_exige_motivo_y_no_crea_empresa(): void
    {
        $this->actingAsSuperAdmin();
        $solicitud = $this->solicitud('test-solicitud-rechazar');

        Livewire::test(Index::class)
            ->call('iniciarRechazo', $solicitud->id)
            ->call('rechazar')
            ->assertHasErrors('motivoRechazo')
            ->set('motivoRechazo', 'Datos de contacto no verificables')
            ->call('rechazar')
            ->assertHasNoErrors();

        $solicitud->refresh();
        $this->assertSame('rechazada', $solicitud->estado);
        $this->assertSame('Datos de contacto no verificables', $solicitud->motivo_rechazo);
        $this->assertNull(Tenant::find('test-solicitud-rechazar'));
    }

    public function test_la_pagina_requiere_super_admin_y_carga_en_el_subdominio_admin(): void
    {
        $this->get('http://admin.courier-saas.test/solicitudes')->assertRedirect(route('stageback.login'));

        $this->actingAsSuperAdmin();
        $this->solicitud('test-solicitud-listado');

        $this->get('http://admin.courier-saas.test/solicitudes')
            ->assertOk()
            ->assertSee('Courier test-solicitud-listado');
    }
}
