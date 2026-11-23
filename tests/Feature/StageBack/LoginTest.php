<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Auth\Login;
use App\Models\SuperAdmin;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * StageBACK -- login real por sesión (guard `super_admin_web`), separado
 * del guard `super_admin` (sanctum) que sigue usando `routes/api.php`.
 */
class LoginTest extends TestCase
{
    public function test_una_ruta_protegida_sin_sesion_redirige_al_login(): void
    {
        $this->get('http://admin.courier-saas.test/empresas')
            ->assertRedirect(route('stageback.login'));
    }

    public function test_credenciales_correctas_inician_sesion_y_credenciales_incorrectas_no(): void
    {
        // central_db_testing es compartida entre tests (no se recrea por test) -- firstOrCreate
        // para no chocar con el UNIQUE de email, mismo patrón que EmpresaOnboardingTest.
        $admin = SuperAdmin::firstOrCreate(['email' => 'login-test@central.test'], ['name' => 'Admin', 'password' => 'clave-correcta']);

        Livewire::test(Login::class)
            ->set('email', 'login-test@central.test')
            ->set('password', 'clave-incorrecta')
            ->call('login')
            ->assertSet('error', 'Credenciales incorrectas.');

        $this->assertGuest('super_admin_web');

        Livewire::test(Login::class)
            ->set('email', 'login-test@central.test')
            ->set('password', 'clave-correcta')
            ->call('login')
            ->assertRedirect(route('stageback.empresas.index'));

        $this->assertAuthenticatedAs($admin, 'super_admin_web');

        $this->get('http://admin.courier-saas.test/empresas')->assertOk();
    }

    public function test_logout_cierra_la_sesion(): void
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'logout-test@central.test'], ['name' => 'Admin', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        $this->get('http://admin.courier-saas.test/empresas')->assertOk();

        $this->post('http://admin.courier-saas.test/logout')->assertRedirect(route('stageback.login'));

        $this->assertGuest('super_admin_web');
        $this->get('http://admin.courier-saas.test/empresas')->assertRedirect(route('stageback.login'));
    }
}
