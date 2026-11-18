<?php

namespace Tests\Feature;

use App\Actions\ApproveSettlementAction;
use App\Actions\CreateSettlementAction;
use App\Models\NotificationLog;
use App\Models\Shipment;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T20 del plan: notification_logs registra cada notificacion real enviada
 * (BROADCAST_CONNECTION=null y MAIL_MAILER=array en phpunit.xml, asi que estos
 * canales "envian" sin red real -- el canal 'broadcast' solo deja de dar
 * falsos "sent" cuando Reverb de verdad rechaza la conexion, algo que se probo
 * a mano contra el tenant demo real, no aca, ver el brain doc).
 */
class NotificationLogTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_guia_creada_notifica_a_los_despachadores_y_lo_deja_en_notification_logs(): void
    {
        $tenant = $this->createTenant('test-notiflog-creada');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-notiflog-creada.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        User::create(['name' => 'C', 'email' => 'c@test-notiflog-creada.test', 'password' => bcrypt('x'), 'role' => 'cajero']);

        $shipment = Shipment::create([
            'tracking_number' => 'TLOG-1',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $this->assertSame(1, $despachador->notifications()->count());

        $logs = NotificationLog::where('shipment_id', $shipment->id)->get();
        $this->assertSame(['broadcast', 'database'], $logs->pluck('channel')->sort()->values()->all());
        $this->assertTrue($logs->every(fn ($log) => $log->status === 'sent'));
        $this->assertSame('d@test-notiflog-creada.test', $logs->first()->recipient);
    }

    public function test_ruta_asignada_notifica_al_mensajero_sin_mail(): void
    {
        $tenant = $this->createTenant('test-notiflog-ruta');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-ruta.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $shipment = Shipment::create([
            'tracking_number' => 'TLOG-2',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $shipment->update(['courier_id' => $mensajero->id]);

        $this->assertSame(1, $mensajero->notifications()->count());
        $canales = NotificationLog::where('shipment_id', $shipment->id)->pluck('channel')->sort()->values()->all();
        $this->assertSame(['broadcast', 'database'], $canales);
        $this->assertNotContains('mail', $canales);
    }

    public function test_paquete_en_camino_no_va_a_la_bandeja_pero_entregado_si(): void
    {
        $tenant = $this->createTenant('test-notiflog-matriz');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-matriz.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $shipment = Shipment::create([
            'tracking_number' => 'TLOG-3',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $mensajero->id,
        ]);

        $shipment->update(['status' => 'in_transit']);
        $enEstado = fn (string $status) => $mensajero->notifications()->get()->filter(fn ($n) => $n->data['status'] === $status)->count();
        $this->assertSame(0, $enEstado('in_transit'));
        $this->assertSame(
            0,
            NotificationLog::where('shipment_id', $shipment->id)->where('channel', 'database')->count(),
            '"Paquete en camino" no va a la bandeja (database) por la matriz del charter.',
        );

        $shipment->update(['status' => 'delivered']);
        $this->assertSame(1, $enEstado('delivered'));
        $this->assertSame(
            1,
            NotificationLog::where('shipment_id', $shipment->id)->where('channel', 'database')->count(),
            '"Entregado" si va a la bandeja -- aca la matriz vuelve a pedir los 3 canales.',
        );
    }

    public function test_liquidacion_aprobada_notifica_al_mensajero_y_queda_sin_shipment_id(): void
    {
        $tenant = $this->createTenant('test-notiflog-settle');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-settle.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $admin = User::create(['name' => 'A', 'email' => 'a@test-notiflog-settle.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');

        Shipment::create([
            'tracking_number' => 'TLOG-4',
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            'courier_id' => $mensajero->id, 'cod_amount' => 40, 'status' => 'delivered', 'delivered_at' => now(),
        ]);

        $settlement = (new CreateSettlementAction)->handle([
            'courier_id' => $mensajero->id,
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->addDay()->toDateString(),
        ]);
        (new ApproveSettlementAction)->handle($settlement);

        $this->assertSame(1, $mensajero->notifications()->count());

        $logs = NotificationLog::whereNull('shipment_id')->get();
        $this->assertSame(['broadcast', 'database', 'mail'], $logs->pluck('channel')->sort()->values()->all());
        $this->assertTrue($logs->every(fn ($log) => $log->status === 'sent'));
    }
}
