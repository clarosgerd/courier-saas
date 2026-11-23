<?php

namespace Tests\Feature\Producto;

use App\Livewire\Producto\Registro;
use App\Mail\SolicitudRecibida;
use App\Models\SolicitudEmpresa;
use App\Models\Tenant;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Registro de autoservicio en el dominio pelado + mapa de dominios estilo rentsalon-pro. */
class RegistroTest extends TestCase
{
    use CreatesTenants;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('registro-empresa:127.0.0.1');
    }

    protected function tearDown(): void
    {
        SolicitudEmpresa::where('slug', 'like', 'test-registro-%')->delete();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_el_dominio_pelado_sirve_la_landing_y_el_registro_no_stageback(): void
    {
        $this->get('http://courier-saas.test/')->assertOk()->assertSee('Registrar mi empresa');
        $this->get('http://courier-saas.test/registro')->assertOk()->assertSee('Registrá tu empresa courier');
        $this->get('http://courier-saas.test/empresas')->assertNotFound();
    }

    public function test_stageback_vive_en_el_subdominio_admin(): void
    {
        $this->get('http://admin.courier-saas.test/empresas')->assertRedirect(route('stageback.login'));
        $this->assertSame('http://admin.courier-saas.test/login', route('stageback.login'));
    }

    public function test_enviar_el_formulario_crea_una_solicitud_pendiente_sin_crear_ninguna_empresa(): void
    {
        Mail::fake();

        Livewire::test(Registro::class)
            ->set('nombreEmpresa', 'Courier Prueba Registro')
            ->set('slug', 'test-registro-ok')
            ->set('contactoNombre', 'Ana Pérez')
            ->set('email', 'Ana@Ejemplo.com')
            ->set('telefono', '70000000')
            ->call('enviar')
            ->assertHasNoErrors()
            ->assertSet('enviada', true)
            ->assertSee('Recibimos tu solicitud');

        $solicitud = SolicitudEmpresa::where('slug', 'test-registro-ok')->firstOrFail();
        $this->assertSame('pendiente', $solicitud->estado);
        $this->assertSame('ana@ejemplo.com', $solicitud->email);
        $this->assertNull(Tenant::find('test-registro-ok'));
        Mail::assertSent(SolicitudRecibida::class, fn (SolicitudRecibida $m) => $m->hasTo('ana@ejemplo.com'));
    }

    public function test_sugiere_el_subdominio_a_partir_del_nombre_hasta_que_lo_editan(): void
    {
        Livewire::test(Registro::class)
            ->set('nombreEmpresa', 'Envíos Rápidos Ñandú')
            ->assertSet('slug', 'envios-rapidos-nandu')
            ->set('slug', 'mi-propio')
            ->set('nombreEmpresa', 'Otro Nombre')
            ->assertSet('slug', 'mi-propio');
    }

    public function test_rechaza_subdominios_reservados_ocupados_o_ya_solicitados(): void
    {
        $this->createTenant('test-registro-ocupado');
        tenancy()->end();
        SolicitudEmpresa::create([
            'nombre_empresa' => 'Ya pedida', 'slug' => 'test-registro-pedido',
            'contacto_nombre' => 'X', 'email' => 'x@ejemplo.com',
        ]);

        foreach (['admin' => 'reservado', 'test-registro-ocupado' => 'ya está tomado', 'test-registro-pedido' => 'ya está tomado', 'Con Espacios' => 'minúsculas'] as $slug => $mensaje) {
            Livewire::test(Registro::class)
                ->set('nombreEmpresa', 'Empresa')
                ->set('slug', $slug)
                ->set('contactoNombre', 'Ana')
                ->set('email', 'ana@ejemplo.com')
                ->call('enviar')
                ->assertHasErrors('slug')
                ->assertSee($mensaje);
        }
    }

    public function test_el_honeypot_no_guarda_nada_pero_responde_igual(): void
    {
        Livewire::test(Registro::class)
            ->set('nombreEmpresa', 'Bot')
            ->set('slug', 'test-registro-bot')
            ->set('contactoNombre', 'Bot')
            ->set('email', 'bot@ejemplo.com')
            ->set('website', 'http://spam.example')
            ->call('enviar')
            ->assertSet('enviada', true);

        $this->assertFalse(SolicitudEmpresa::where('slug', 'test-registro-bot')->exists());
    }

    public function test_limita_los_envios_por_ip(): void
    {
        foreach (range(1, 6) as $i) {
            $componente = Livewire::test(Registro::class)
                ->set('nombreEmpresa', "Empresa {$i}")
                ->set('slug', "test-registro-limite-{$i}")
                ->set('contactoNombre', 'Ana')
                ->set('email', 'ana@ejemplo.com')
                ->call('enviar');
        }

        $componente->assertHasErrors('nombreEmpresa')->assertSet('enviada', false);
        $this->assertSame(5, SolicitudEmpresa::where('slug', 'like', 'test-registro-limite-%')->count());
    }
}
