<?php

namespace Tests\Feature;

use App\Models\Rate;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T23 del plan: GET /audit-logs, exclusivo admin. */
class AuditLogTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_el_endpoint_muestra_el_valor_anterior_y_el_nuevo_y_solo_admin_puede_verlo(): void
    {
        $tenant = $this->createTenant('test-audit-logs');
        tenancy()->initialize($tenant);

        $admin = User::create(['name' => 'Admin', 'email' => 'admin@test-audit-logs.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $cajero = User::create(['name' => 'Cajero', 'email' => 'cajero@test-audit-logs.test', 'password' => bcrypt('x'), 'role' => 'cajero']);

        $this->actingAs($admin, 'sanctum');
        $rate = Rate::create(['type' => 'zone', 'origin_city' => 'A', 'destination_city' => 'B', 'price' => 20.00]);
        $rate->update(['price' => 25.00]);

        tenancy()->end();

        $adminToken = $this->postJson('http://test-audit-logs.courier-saas.test/api/login', [
            'email' => 'admin@test-audit-logs.test', 'password' => 'x',
        ])->json('token');

        $response = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('http://test-audit-logs.courier-saas.test/api/audit-logs?entidad=rate')
            ->assertOk()
            ->json('data');

        $actualizacion = collect($response)->firstWhere('event', 'updated');
        $this->assertNotNull($actualizacion, 'Debe haber un evento "updated" en la auditoría');
        $this->assertSame('20.00', $actualizacion['cambios']['old']['price']);
        $this->assertSame('25.00', $actualizacion['cambios']['attributes']['price']);
        $this->assertSame('Admin', $actualizacion['causer']['name']);

        Auth::forgetGuards();

        $cajeroToken = $this->postJson('http://test-audit-logs.courier-saas.test/api/login', [
            'email' => 'cajero@test-audit-logs.test', 'password' => 'x',
        ])->json('token');

        $this->withHeader('Authorization', "Bearer {$cajeroToken}")
            ->getJson('http://test-audit-logs.courier-saas.test/api/audit-logs')
            ->assertForbidden();

        tenancy()->end();
    }
}
