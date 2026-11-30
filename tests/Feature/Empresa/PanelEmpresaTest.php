<?php

namespace Tests\Feature\Empresa;

use App\Actions\CrearEmpresaAction;
use App\Livewire\Empresa\CambiarPassword;
use App\Livewire\Empresa\Login;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Login web + cambio obligatorio de la contraseña temporal + panel, en el dominio de la empresa. */
class PanelEmpresaTest extends TestCase
{
    use CreatesTenants;

    private const HOST = 'http://test-panel-empresa.courier-saas.test';

    private Tenant $tenant;

    private string $passwordTemporal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createdTenantIds[] = 'test-panel-empresa';
        $resultado = (new CrearEmpresaAction)->handle([
            'name' => 'Courier Panel', 'slug' => 'test-panel-empresa',
            'admin_nombre' => 'Ana Pérez', 'admin_email' => 'ana@panel.test',
        ]);
        $this->tenant = $resultado['tenant'];
        $this->passwordTemporal = $resultado['password_temporal'];
    }

    protected function tearDown(): void
    {
        Auth::guard('web')->logout();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function admin(): User
    {
        tenancy()->initialize($this->tenant);

        return User::where('email', 'ana@panel.test')->firstOrFail();
    }

    public function test_no_hay_listado_web_publico_de_guias(): void
    {
        // La vieja página /shipments listaba todas las guías sin pedir login: ya no existe (se ven por la API).
        $this->get(self::HOST.'/shipments')->assertNotFound();
    }

    public function test_sin_sesion_el_panel_manda_al_login_de_la_empresa_no_al_de_stageback(): void
    {
        $this->get(self::HOST.'/panel')->assertRedirect(self::HOST.'/login');
        tenancy()->end();
        $this->get(self::HOST.'/login')->assertOk()->assertSee('Panel de la empresa')->assertSee('Courier Panel');
    }

    public function test_el_admin_entra_con_la_temporal_y_lo_obliga_a_cambiarla_antes_del_panel(): void
    {
        $admin = $this->admin();
        $this->assertTrue($admin->debe_cambiar_password);

        Livewire::test(Login::class)
            ->set('email', 'ANA@panel.test')
            ->set('password', $this->passwordTemporal)
            ->call('login')
            ->assertRedirect(route('empresa.password'));

        // Con la temporal, el panel no deja pasar.
        $this->actingAs($admin, 'web');
        tenancy()->end();
        $this->get(self::HOST.'/panel')->assertRedirect(self::HOST.'/password');

        tenancy()->initialize($this->tenant);
        Livewire::test(CambiarPassword::class)
            ->set('actual', $this->passwordTemporal)
            ->set('nueva', 'corta1')
            ->set('nueva_confirmation', 'corta1')
            ->call('guardar')
            ->assertHasErrors('nueva')
            ->set('nueva', 'NuevaClave2026')
            ->set('nueva_confirmation', 'NuevaClave2026')
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertRedirect(route('empresa.panel'));

        $admin->refresh();
        $this->assertFalse($admin->debe_cambiar_password);
        $this->assertTrue(Hash::check('NuevaClave2026', $admin->password));

        tenancy()->end();
        $this->get(self::HOST.'/panel')
            ->assertOk()
            ->assertSee('Courier Panel')
            ->assertSee('Período de prueba')
            ->assertSee('Servicios activos');
    }

    public function test_credenciales_malas_o_usuario_no_admin_no_entran(): void
    {
        $this->admin();
        User::create(['name' => 'Mensajero', 'email' => 'moto@panel.test', 'password' => 'ClaveMoto2026', 'role' => 'mensajero']);

        Livewire::test(Login::class)
            ->set('email', 'ana@panel.test')->set('password', 'incorrecta')
            ->call('login')
            ->assertSet('error', 'Credenciales incorrectas.')
            ->assertNoRedirect();

        Livewire::test(Login::class)
            ->set('email', 'moto@panel.test')->set('password', 'ClaveMoto2026')
            ->call('login')
            ->assertSet('error', 'Credenciales incorrectas.');

        $this->assertFalse(Auth::guard('web')->check());
    }
}
