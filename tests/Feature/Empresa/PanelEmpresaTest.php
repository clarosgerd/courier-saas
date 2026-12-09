<?php

namespace Tests\Feature\Empresa;

use App\Actions\CrearEmpresaAction;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * El panel de la empresa es StageADMIN en React (/admin): el viejo panel Blade (/login, /password,
 * /panel) ya no existe y sus direcciones llevan a la app. El primer ingreso con la contraseña
 * temporal se resuelve por la API (la app muestra el cambio obligatorio).
 */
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
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_no_hay_listado_web_publico_de_guias(): void
    {
        // La vieja página /shipments listaba todas las guías sin pedir login: ya no existe (se ven por la API).
        $this->get(self::HOST.'/shipments')->assertNotFound();
    }

    public function test_las_direcciones_del_panel_viejo_llevan_a_stageadmin(): void
    {
        foreach (['/login', '/password', '/panel'] as $ruta) {
            $this->get(self::HOST.$ruta)->assertRedirect(self::HOST.'/admin');
        }
        // Ya no hay login con sesión en el dominio de la empresa.
        $this->post(self::HOST.'/logout')->assertNotFound();
    }

    public function test_el_sitio_publico_enlaza_el_acceso_del_equipo_a_stageadmin(): void
    {
        $this->get(self::HOST.'/')->assertOk()->assertSee(self::HOST.'/admin', false);
    }

    public function test_el_admin_entra_con_la_temporal_y_la_api_lo_obliga_a_cambiarla(): void
    {
        $login = $this->postJson(self::HOST.'/api/login', ['email' => 'ANA@panel.test', 'password' => $this->passwordTemporal])
            ->assertOk()->assertJsonPath('user.debe_cambiar_password', true);
        $token = $login->json('token');

        // Con la temporal no opera: solo /me y /password.
        $this->withToken($token)->getJson(self::HOST.'/api/admin/tablero')->assertForbidden();
        $this->withToken($token)->getJson(self::HOST.'/api/me')->assertOk();

        $this->withToken($token)->postJson(self::HOST.'/api/password', ['actual' => $this->passwordTemporal, 'nueva' => 'NuevaClave2026', 'nueva_confirmation' => 'NuevaClave2026'])
            ->assertOk()->assertJsonPath('debe_cambiar_password', false);

        tenancy()->initialize($this->tenant);
        $admin = User::where('email', 'ana@panel.test')->firstOrFail();
        $this->assertFalse($admin->debe_cambiar_password);
        $this->assertTrue(Hash::check('NuevaClave2026', $admin->password));
    }
}
