<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T16 del plan. Sin RefreshDatabase (ver TenantIsolationTest) -- cada test crea su
 * propio super_admin/tenant con datos unicos y limpia en tearDown.
 *
 * Bug real de testing encontrado armando este archivo: el guard 'sanctum' cachea el
 * usuario resuelto en la instancia de guard (no por request) -- loguearse como 2
 * usuarios distintos dentro del MISMO metodo de test con tokens Bearer reales hacia
 * que el segundo siguiera resolviendo al primero. Auth::forgetGuards() entre
 * requests de distinto usuario lo soluciona (en produccion no aplica: cada request
 * real es un proceso PHP nuevo).
 */
class AuthTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_super_admin_puede_loguearse_y_password_incorrecta_se_rechaza(): void
    {
        SuperAdmin::create([
            'name' => 'Super Test', 'email' => 'super-auth-test@courier-saas.test', 'password' => bcrypt('password'),
        ]);

        $this->postJson('/api/login', [
            'email' => 'super-auth-test@courier-saas.test', 'password' => 'password',
        ])->assertOk()->assertJsonStructure(['super_admin' => ['id', 'name', 'email'], 'token']);

        $this->postJson('/api/login', [
            'email' => 'super-auth-test@courier-saas.test', 'password' => 'mala',
        ])->assertStatus(422);

        SuperAdmin::where('email', 'super-auth-test@courier-saas.test')->delete();
    }

    public function test_rol_admin_entra_a_shipments_y_mensajero_queda_bloqueado(): void
    {
        $tenant = $this->createTenant('test-auth-roles');
        tenancy()->initialize($tenant);

        User::create(['name' => 'Admin', 'email' => 'admin@test-auth-roles.test', 'password' => bcrypt('password'), 'role' => 'admin']);
        User::create(['name' => 'Mensajero', 'email' => 'mensajero@test-auth-roles.test', 'password' => bcrypt('password'), 'role' => 'mensajero']);

        tenancy()->end();

        $adminToken = $this->postJson('http://test-auth-roles.courier-saas.test/api/login', [
            'email' => 'admin@test-auth-roles.test', 'password' => 'password',
        ])->assertOk()->json('token');

        $mensajeroToken = $this->postJson('http://test-auth-roles.courier-saas.test/api/login', [
            'email' => 'mensajero@test-auth-roles.test', 'password' => 'password',
        ])->assertOk()->json('token');

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('http://test-auth-roles.courier-saas.test/api/shipments')
            ->assertOk();

        Auth::forgetGuards();

        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->getJson('http://test-auth-roles.courier-saas.test/api/shipments')
            ->assertForbidden();

        Auth::forgetGuards();

        $this->withoutHeader('Authorization')
            ->getJson('http://test-auth-roles.courier-saas.test/api/shipments')
            ->assertUnauthorized();

        tenancy()->end();
    }

    public function test_un_token_de_super_admin_no_sirve_contra_la_api_de_un_tenant(): void
    {
        $superAdmin = SuperAdmin::create([
            'name' => 'Super Cross', 'email' => 'super-cross-test@courier-saas.test', 'password' => bcrypt('password'),
        ]);
        $token = $superAdmin->createToken('api')->plainTextToken;

        $tenant = $this->createTenant('test-auth-cross');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://test-auth-cross.courier-saas.test/api/shipments')
            ->assertUnauthorized();

        // La request anterior dejo la conexion por defecto apuntando al tenant
        // (InitializeTenancyByDomain no se "deshace" sola entre requests simuladas,
        // a diferencia de produccion donde cada request real es un proceso nuevo).
        tenancy()->end();

        SuperAdmin::where('email', 'super-cross-test@courier-saas.test')->delete();
    }
}
