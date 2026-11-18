<?php

namespace Tests\Feature;

use App\Models\Shipment;
use App\Models\Tenant;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Database\Models\Domain;
use Tests\TestCase;

/** T04 del plan: comando para crear tenants de prueba (BD real aislada y migrada). */
class CrearTenantPruebaCommandTest extends TestCase
{
    protected array $createdTenantIds = [];

    protected function tearDown(): void
    {
        tenancy()->end();

        foreach ($this->createdTenantIds as $id) {
            Tenant::find($id)?->delete();
        }

        parent::tearDown();
    }

    public function test_crea_un_tenant_real_con_bd_aislada_y_migrada(): void
    {
        $id = 'test-cmd-'.uniqid();
        $this->createdTenantIds[] = $id;

        $this->artisan('tenants:crear-prueba', ['id' => $id])
            ->expectsOutputToContain("Tenant '{$id}' creado.")
            ->assertExitCode(0);

        $tenant = Tenant::find($id);
        $this->assertNotNull($tenant);
        $this->assertSame("{$id}.courier-saas.test", $tenant->domains()->first()->domain);

        // La BD realmente existe, esta migrada y es la del tenant correcto -- no
        // alcanza con que el comando diga "creado", hay que entrar a esa BD real.
        tenancy()->initialize($tenant);
        $this->assertTrue(Schema::hasTable('shipments'));
        $this->assertSame(0, Shipment::count());
    }

    public function test_rechaza_id_duplicado(): void
    {
        $id = 'test-cmd-dup-'.uniqid();
        $this->createdTenantIds[] = $id;

        $this->artisan('tenants:crear-prueba', ['id' => $id])->assertExitCode(0);

        $this->artisan('tenants:crear-prueba', ['id' => $id])
            ->expectsOutputToContain("Ya existe un tenant con id '{$id}'.")
            ->assertExitCode(1);
    }

    public function test_rechaza_formato_de_id_invalido_sin_crear_nada(): void
    {
        $this->artisan('tenants:crear-prueba', ['id' => 'Empresa_Invalida'])
            ->assertExitCode(1);

        $this->assertNull(Tenant::find('Empresa_Invalida'));
    }

    public function test_rechaza_dominio_ya_usado_por_otro_tenant(): void
    {
        $id1 = 'test-cmd-dom1-'.uniqid();
        $id2 = 'test-cmd-dom2-'.uniqid();
        $this->createdTenantIds[] = $id1;
        $this->createdTenantIds[] = $id2;

        $this->artisan('tenants:crear-prueba', ['id' => $id1])->assertExitCode(0);

        $this->artisan('tenants:crear-prueba', [
            'id' => $id2,
            '--dominio' => "{$id1}.courier-saas.test",
        ])->assertExitCode(1);

        $this->assertNull(Tenant::find($id2));
        $this->assertSame(1, Domain::where('domain', "{$id1}.courier-saas.test")->count());
    }
}
