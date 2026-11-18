<?php

namespace Tests\Feature;

use App\Actions\ApproveSettlementAction;
use App\Actions\CreateSettlementAction;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T22 del plan: liquidaciones COD (cierre por repartidor). */
class SettlementLifecycleTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_liquida_solo_las_guias_cod_entregadas_y_sin_liquidar_del_mensajero(): void
    {
        $tenant = $this->createTenant('test-settlement');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-settlement.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $admin = User::create(['name' => 'A', 'email' => 'a@test-settlement.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');

        foreach ([50, 75, 30] as $i => $cod) {
            Shipment::create([
                'tracking_number' => 'TS-'.$i,
                'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
                'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                'courier_id' => $mensajero->id, 'cod_amount' => $cod,
                'status' => 'delivered', 'delivered_at' => now(),
            ]);
        }
        // No entregada -- no debe entrar.
        $noEntregada = Shipment::create([
            'tracking_number' => 'TS-NOENT',
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $mensajero->id, 'cod_amount' => 999, 'status' => 'in_transit',
        ]);

        $settlement = (new CreateSettlementAction)->handle([
            'courier_id' => $mensajero->id,
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->addDay()->toDateString(),
        ]);

        $this->assertSame(3, $settlement->shipments_count);
        $this->assertSame('155.00', $settlement->total_collected);
        $this->assertSame('pending', $settlement->status);
        $this->assertNull($noEntregada->refresh()->settlement_id);

        // Nada mas queda sin liquidar en el mismo periodo.
        $this->expectException(ValidationException::class);
        (new CreateSettlementAction)->handle([
            'courier_id' => $mensajero->id,
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->addDay()->toDateString(),
        ]);
    }

    public function test_aprobar_registra_quien_y_cuando_y_no_se_puede_aprobar_dos_veces(): void
    {
        $tenant = $this->createTenant('test-settlement-approve');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-settlement-approve.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $admin = User::create(['name' => 'A', 'email' => 'a@test-settlement-approve.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');

        Shipment::create([
            'tracking_number' => 'TS-APPROVE',
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $mensajero->id, 'cod_amount' => 40,
            'status' => 'delivered', 'delivered_at' => now(),
        ]);

        $settlement = (new CreateSettlementAction)->handle([
            'courier_id' => $mensajero->id,
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->addDay()->toDateString(),
        ]);

        (new ApproveSettlementAction)->handle($settlement);
        $settlement->refresh();
        $this->assertSame('reconciled', $settlement->status);
        $this->assertSame($admin->id, $settlement->reconciled_by);
        $this->assertNotNull($settlement->reconciled_at);

        $this->expectException(ValidationException::class);
        (new ApproveSettlementAction)->handle($settlement);
    }
}
