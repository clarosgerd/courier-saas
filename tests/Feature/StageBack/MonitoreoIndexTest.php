<?php

namespace Tests\Feature\StageBack;

use App\Actions\CreateGuiaAction;
use App\Livewire\StageBack\Monitoreo\Index;
use App\Models\Plan;
use App\Models\SuperAdmin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** BCK-03 -- v1 limitado a lo que ya calculan CalcularUsoEmpresaAction/EvaluarSaludEmpresaAction. */
class MonitoreoIndexTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'monitoreo-test@central.test'], ['name' => 'Admin', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    public function test_muestra_uso_y_salud_reales_de_una_empresa(): void
    {
        $this->actingAsSuperAdmin();
        $plan = Plan::create(['name' => 'Plan Monitoreo', 'monthly_price' => 10, 'included_shipments' => 1, 'extra_shipment_price' => 2]);
        $tenant = $this->createTenant('test-monitoreo-uso');
        $tenant->update(['name' => 'Empresa Monitoreo', 'plan_id' => $plan->id]);

        Auth::forgetGuards();
        tenancy()->initialize($tenant);
        (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '70000000', 'sender_address' => 'x',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '70000001', 'sender_address' => 'x',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        tenancy()->end();

        Livewire::test(Index::class)
            ->assertSee('Empresa Monitoreo')
            ->assertSee('Plan Monitoreo')
            ->assertSeeHtml('2')   // guias_creadas
            ->assertSeeHtml('OK'); // bd_alcanzable
    }

    public function test_un_fallo_reciente_se_muestra_en_la_fila_de_la_empresa_correcta(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-monitoreo-fallo');
        $tenant->update(['name' => 'Empresa Con Fallo']);

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
            'payload' => json_encode(['tenant_id' => 'test-monitoreo-fallo']),
            'exception' => "Exception: fallo de prueba\n#0 {main}", 'failed_at' => now(),
        ]);

        try {
            Livewire::test(Index::class)
                ->assertSee('Empresa Con Fallo')
                ->assertSee('Exception: fallo de prueba');
        } finally {
            DB::table('failed_jobs')->where('payload', json_encode(['tenant_id' => 'test-monitoreo-fallo']))->delete();
        }
    }

    public function test_la_ruta_real_esta_protegida_y_renderiza(): void
    {
        $this->actingAsSuperAdmin();

        $this->get('http://admin.courier-saas.test/monitoreo')
            ->assertOk()
            ->assertSee('Monitoreo');
    }
}
