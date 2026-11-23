<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Solicitudes\Index;
use App\Mail\EmpresaAprobada;
use App\Mail\SolicitudRechazada;
use App\Models\SolicitudEmpresa;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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
        Mail::fake();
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
        $this->assertTrue($componente->get('aprobada')['correo_enviado']);
        Mail::assertSent(EmpresaAprobada::class, fn (EmpresaAprobada $m) => $m->hasTo('test-solicitud-aprobar@ejemplo.com')
            && $m->passwordTemporal === $password
            && $m->loginUrl === 'http://test-solicitud-aprobar.courier-saas.test/login');

        tenancy()->initialize($tenant);
        $admin = User::where('email', 'test-solicitud-aprobar@ejemplo.com')->firstOrFail();
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertTrue($admin->debe_cambiar_password);
    }

    public function test_si_el_correo_falla_la_empresa_igual_queda_creada_y_avisa(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP caído'));
        $this->actingAsSuperAdmin();
        $solicitud = $this->solicitud('test-solicitud-sin-correo');
        $this->createdTenantIds[] = 'test-solicitud-sin-correo';

        Livewire::test(Index::class)
            ->call('aprobar', $solicitud->id)
            ->assertSet('error', null)
            ->assertSee('No se pudo enviar el correo');

        $this->assertSame('aprobada', $solicitud->refresh()->estado);
        $this->assertNotNull(Tenant::find('test-solicitud-sin-correo'));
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
        Mail::fake();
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
        Mail::assertSent(SolicitudRechazada::class, fn (SolicitudRechazada $m) => $m->hasTo('test-solicitud-rechazar@ejemplo.com')
            && str_contains($m->render(), 'Datos de contacto no verificables'));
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
