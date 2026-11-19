<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T05 del plan -- cierra el modelo de datos de la sección 5 del charter.
 * Regresión del bug real encontrado: sin App\Models\Tenant::getCustomColumns(),
 * VirtualColumn (stancl/tenancy) mete TODO menos 'id' adentro del JSON 'data' --
 * las columnas nuevas se veían "funcionar" leyendo por Eloquent pero la columna
 * real en Postgres quedaba NULL. Este test verifica la columna real, no solo lo
 * que Eloquent reconstruye.
 */
class DataModelT05Test extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_los_campos_nuevos_de_tenant_se_guardan_en_columnas_reales_no_en_data(): void
    {
        $plan = Plan::create([
            'name' => 'Starter', 'monthly_price' => 49.90,
            'included_shipments' => 200, 'extra_shipment_price' => 0.80,
        ]);

        $tenant = $this->createTenant('test-t05-tenant');
        $tenant->update([
            'name' => 'Courier de Prueba', 'slug' => 'test-t05-tenant',
            'status' => 'active', 'plan_id' => $plan->id,
            'branding_config' => ['color' => '#112233'],
            'sin_credentials' => 'secreto-sin-real',
        ]);

        // La prueba real: leer la columna por SQL crudo, no por el atributo de
        // Eloquent (que reconstruye desde 'data' aunque la columna real este vacia).
        $fila = DB::connection('pgsql')
            ->table('tenants')->where('id', 'test-t05-tenant')->first();

        $this->assertSame('Courier de Prueba', $fila->name);
        $this->assertSame('active', $fila->status);
        $this->assertSame($plan->id, $fila->plan_id);
        $this->assertNotNull($fila->branding_config);
        $this->assertNotSame('secreto-sin-real', $fila->sin_credentials, 'sin_credentials debe estar encriptado en la columna real, nunca en texto plano.');

        $tenant->refresh();
        $this->assertSame('secreto-sin-real', $tenant->sin_credentials, 'Pero Eloquent lo debe desencriptar de vuelta al leerlo.');
        $this->assertSame('Starter', $tenant->plan->name);

        $plan->delete();
    }

    public function test_branches_rates_shipments_eventos_settlements_e_invoices_tienen_las_columnas_nuevas(): void
    {
        $tenant = $this->createTenant('test-t05-tenant-cols');
        tenancy()->initialize($tenant);

        $branch = Branch::create(['name' => 'Centro', 'city' => 'Santa Cruz', 'address' => 'Calle X']);
        $this->assertNotNull($branch->id);

        $mensajero = User::create([
            'name' => 'M', 'email' => 'm@test-t05-tenant-cols.test', 'password' => bcrypt('x'),
            'role' => 'mensajero', 'phone' => '70000000', 'is_active' => true,
        ]);
        $this->assertSame('70000000', $mensajero->phone);
        $this->assertTrue($mensajero->is_active);

        $shipment = Shipment::create([
            'tracking_number' => 'T05-1',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'branch_id' => $branch->id, 'qr_transaction_id' => 'QR-123',
        ]);
        $this->assertSame($branch->id, $shipment->branch->id);
        $this->assertSame('QR-123', $shipment->qr_transaction_id);

        // reorder(): events() trae oldest() por defecto (ORDER BY created_at ASC);
        // sin pisarlo, un orderByDesc('id') encadenado se suma como DESEMPATE, no
        // reemplaza el orden primario -- con 2+ eventos de distinto segundo,
        // first() seguía devolviendo el más viejo (bug real encontrado en T45).
        $shipment->events()->create(['status' => 'delivered', 'pod_photo_url' => 'foto.jpg', 'signature_url' => 'firma.png', 'lat' => -17.78, 'lng' => -63.18]);
        $this->assertSame('foto.jpg', $shipment->events()->reorder('id', 'desc')->first()->pod_photo_url);

        $invoice = Invoice::create(['shipment_id' => $shipment->id, 'nit_ci' => '999', 'amount' => 10]);
        $this->assertSame('pending', $invoice->sin_status);

        $this->assertTrue(Schema::hasColumns('rates', ['zone_name']));
        $this->assertTrue(Schema::hasColumns('settlements', ['type', 'total_fees_deducted', 'net_amount']));
    }
}
