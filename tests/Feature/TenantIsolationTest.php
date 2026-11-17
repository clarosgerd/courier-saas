<?php

namespace Tests\Feature;

use App\Models\Shipment;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * R06 del plan de proyecto ("Fuga de datos entre tenants", riesgo Critico):
 * un dato creado en la BD de un tenant no puede verse desde otro. Usa 2 tenants
 * REALES (BD de Postgres de verdad cada uno), no mocks.
 *
 * Sin RefreshDatabase/DatabaseTransactions a proposito: envuelven cada test en una
 * transaccion, y Postgres no permite CREATE DATABASE dentro de una transaccion --
 * incompatible con crear tenants reales. central_db_testing se migra una sola vez
 * fuera del test runner (ver brain/), y cleanupTenants() en tearDown deja las tablas
 * tenants/domains limpias sin necesitar wrap transaccional.
 */
class TenantIsolationTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_shipments_creados_en_un_tenant_no_son_visibles_desde_otro(): void
    {
        $tenantA = $this->createTenant('test-tenant-a');
        $tenantB = $this->createTenant('test-tenant-b');

        tenancy()->initialize($tenantA);
        $shipment = Shipment::create([
            'tracking_number' => 'TEST-ISO-1',
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $this->assertSame(1, Shipment::count());
        tenancy()->end();

        tenancy()->initialize($tenantB);
        $this->assertSame(0, Shipment::count(), 'Tenant B no debe ver shipments de Tenant A');
        $this->assertNull(Shipment::where('tracking_number', 'TEST-ISO-1')->first());
        tenancy()->end();

        // Las BDs son fisicamente distintas, no solo un filtro por tenant_id en una BD compartida.
        $this->assertNotSame(
            $tenantA->database()->getName(),
            $tenantB->database()->getName(),
        );
    }

    public function test_un_tenant_borrado_borra_su_base_de_datos_real(): void
    {
        $tenant = $this->createTenant('test-tenant-delete');
        $dbName = $tenant->database()->getName();

        $this->assertNotEmpty(
            DB::select('SELECT 1 FROM pg_database WHERE datname = ?', [$dbName]),
        );

        $tenant->delete();

        $this->assertEmpty(
            DB::select('SELECT 1 FROM pg_database WHERE datname = ?', [$dbName]),
        );

        // Ya se borro -- que cleanupTenants() no intente borrarlo de nuevo.
        $this->createdTenantIds = array_diff($this->createdTenantIds, ['test-tenant-delete']);
    }
}
