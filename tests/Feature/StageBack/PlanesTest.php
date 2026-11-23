<?php

namespace Tests\Feature\StageBack;

use App\Actions\AprobarSolicitudEmpresaAction;
use App\Livewire\Producto\Registro;
use App\Livewire\StageBack\Empresas\Show;
use App\Livewire\StageBack\Planes\Index;
use App\Livewire\StageBack\Solicitudes\Index as SolicitudesIndex;
use App\Mail\PlanCambiado;
use App\Models\Plan;
use App\Models\SolicitudEmpresa;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Planes: ABM en StageBACK, oferta en landing/registro, plan al aprobar y uso del mes en la ficha. */
class PlanesTest extends TestCase
{
    use CreatesTenants;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        RateLimiter::clear('registro-empresa:127.0.0.1');
    }

    protected function tearDown(): void
    {
        tenancy()->end();
        SolicitudEmpresa::where('slug', 'like', 'test-plan-%')->delete();
        $this->cleanupTenants();
        Plan::where('name', 'like', 'Test Plan%')->delete();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'planes-test@central.test'], ['name' => 'Admin Planes', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    private function plan(string $nombre, array $extra = []): Plan
    {
        return Plan::create($extra + ['name' => $nombre, 'monthly_price' => 150, 'included_shipments' => 100, 'extra_shipment_price' => 1.5]);
    }

    public function test_crea_edita_y_desactiva_planes_y_no_borra_uno_con_empresas(): void
    {
        $this->actingAsSuperAdmin();

        Livewire::test(Index::class)
            ->call('nuevo')
            ->set('form.name', 'Test Plan Básico')
            ->set('form.monthly_price', '199.90')
            ->set('form.included_shipments', '300')
            ->set('form.extra_shipment_price', '1.20')
            ->set('form.caracteristicas', "Sitio público propio\n\n  Cotizador en línea  \n")
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertSee('Test Plan Básico');

        $plan = Plan::where('name', 'Test Plan Básico')->firstOrFail();
        $this->assertSame(['Sitio público propio', 'Cotizador en línea'], $plan->caracteristicas());
        $this->assertSame(300, $plan->included_shipments);

        $tenant = $this->createTenant('test-plan-con-empresa');
        $tenant->update(['plan_id' => $plan->id]);

        Livewire::test(Index::class)
            ->call('eliminar', $plan->id)
            ->assertSee('desactivalo en lugar de eliminarlo')
            ->call('alternarActivo', $plan->id);

        $this->assertFalse($plan->refresh()->activo);
        $this->assertNotNull(Plan::find($plan->id));

        $this->get('http://admin.courier-saas.test/planes')->assertOk()->assertSee('Test Plan Básico');
    }

    public function test_la_landing_y_el_registro_solo_ofrecen_planes_activos_y_publicos(): void
    {
        $this->plan('Test Plan Visible', ['features' => ['Soporte por WhatsApp']]);
        $this->plan('Test Plan Oculto', ['publico' => false]);
        $this->plan('Test Plan Inactivo', ['activo' => false]);

        $this->get('http://courier-saas.test/')
            ->assertOk()
            ->assertSee('Test Plan Visible')
            ->assertSee('Soporte por WhatsApp')
            ->assertDontSee('Test Plan Oculto')
            ->assertDontSee('Test Plan Inactivo');

        Livewire::test(Registro::class)
            ->assertSee('Test Plan Visible')
            ->assertDontSee('Test Plan Oculto');
    }

    public function test_el_plan_elegido_en_el_registro_se_aplica_al_aprobar_y_se_puede_cambiar(): void
    {
        $elegido = $this->plan('Test Plan Elegido');
        $otro = $this->plan('Test Plan Otro');
        $oculto = $this->plan('Test Plan Interno', ['publico' => false]);

        Livewire::test(Registro::class)
            ->set('nombreEmpresa', 'Courier Plan')->set('slug', 'test-plan-registro')
            ->set('contactoNombre', 'Ana')->set('email', 'ana@plan.test')
            ->set('planId', $oculto->id)->call('enviar')
            ->assertHasErrors('planId')
            ->set('planId', $elegido->id)->call('enviar')
            ->assertHasNoErrors();

        $solicitud = SolicitudEmpresa::where('slug', 'test-plan-registro')->firstOrFail();
        $this->assertSame($elegido->id, $solicitud->plan_id);

        // El super admin lo cambia antes de aprobar.
        $this->actingAsSuperAdmin();
        $this->createdTenantIds[] = 'test-plan-registro';
        Livewire::test(SolicitudesIndex::class)
            ->assertSee('Test Plan Elegido')
            ->set("planes.{$solicitud->id}", $otro->id)
            ->call('aprobar', $solicitud->id)
            ->assertSet('error', null);

        $this->assertSame($otro->id, Tenant::findOrFail('test-plan-registro')->plan_id);
        $this->assertSame($otro->id, $solicitud->refresh()->plan_id);
    }

    public function test_aprobar_sin_plan_sigue_funcionando(): void
    {
        $solicitud = SolicitudEmpresa::create([
            'nombre_empresa' => 'Sin Plan', 'slug' => 'test-plan-sin', 'contacto_nombre' => 'X', 'email' => 'x@plan.test', 'estado' => 'pendiente',
        ]);
        $this->createdTenantIds[] = 'test-plan-sin';

        (new AprobarSolicitudEmpresaAction)->handle($solicitud, $this->actingAsSuperAdmin());

        $this->assertNull(Tenant::findOrFail('test-plan-sin')->plan_id);
    }

    public function test_cambiar_el_plan_desde_la_ficha_avisa_a_los_admins_activos(): void
    {
        $this->actingAsSuperAdmin();
        $basico = $this->plan('Test Plan Aviso A');
        $pro = $this->plan('Test Plan Aviso B', ['features' => ['Hasta 5 sucursales']]);
        $tenant = $this->createTenant('test-plan-aviso');
        $tenant->run(function () {
            User::create(['name' => 'Admin', 'email' => 'admin@plan-aviso.test', 'password' => 'Clave2026x', 'role' => 'admin']);
            User::create(['name' => 'Baja', 'email' => 'baja@plan-aviso.test', 'password' => 'Clave2026x', 'role' => 'admin', 'is_active' => false]);
        });
        tenancy()->end();
        $tenant->update(['plan_id' => $basico->id]);

        Livewire::test(Show::class, ['tenant' => $tenant->fresh()])
            ->call('editar')->set('planId', $pro->id)->call('guardar')
            ->assertSee('Se avisó por correo a admin@plan-aviso.test');

        Mail::assertSent(PlanCambiado::class, fn (PlanCambiado $m) => $m->hasTo('admin@plan-aviso.test')
            && ! $m->hasTo('baja@plan-aviso.test')
            && $m->anterior?->id === $basico->id && $m->nuevo?->id === $pro->id
            && str_contains($m->render(), 'Hasta 5 sucursales'));

        // Guardar sin tocar el plan no vuelve a avisar.
        Mail::fake();
        Livewire::test(Show::class, ['tenant' => $tenant->fresh()])
            ->call('editar')->set('name', 'Otro nombre')->call('guardar');
        Mail::assertNothingSent();
    }

    public function test_la_ficha_muestra_el_uso_del_mes_contra_el_plan(): void
    {
        $this->actingAsSuperAdmin();
        $plan = $this->plan('Test Plan Uso', ['included_shipments' => 50]);
        $tenant = $this->createTenant('test-plan-uso');
        tenancy()->end();
        $tenant->update(['plan_id' => $plan->id]);

        Livewire::test(Show::class, ['tenant' => $tenant->fresh()])
            ->assertSee('Uso de '.now()->locale('es')->translatedFormat('F Y'))
            ->assertSee('0 de 50 guías')
            ->assertSee('Test Plan Uso');

        $sinPlan = $this->createTenant('test-plan-uso-sin');
        tenancy()->end();
        Livewire::test(Show::class, ['tenant' => $sinPlan->fresh()])
            ->assertSee('Sin plan asignado');
    }
}
