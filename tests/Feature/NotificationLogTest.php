<?php

namespace Tests\Feature;

use App\Actions\ApproveSettlementAction;
use App\Actions\CreateGuiaAction;
use App\Actions\CreateSettlementAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Guia;
use App\Models\NotificationLog;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T20 del plan: notification_logs registra cada notificacion real enviada.
 * Fase 2b: retyped a Guia (notification_logs.guia_id en vez de shipment_id).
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

    private function crearGuia(array $extra = []): Guia
    {
        return (new CreateGuiaAction)->handle([
            'sender_name' => 'A', 'sender_phone' => '1', 'sender_address' => 'a',
            'recipient_name' => 'B', 'recipient_phone' => '2', 'recipient_address' => 'b',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            ...$extra,
        ]);
    }

    public function test_guia_creada_notifica_a_los_despachadores_y_lo_deja_en_notification_logs(): void
    {
        $tenant = $this->createTenant('test-notiflog-creada');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-notiflog-creada.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        User::create(['name' => 'C', 'email' => 'c@test-notiflog-creada.test', 'password' => bcrypt('x'), 'role' => 'cajero']);

        $guia = $this->crearGuia();

        $this->assertSame(1, $despachador->notifications()->count());

        $logs = NotificationLog::where('guia_id', $guia->id)->get();
        $this->assertSame(['broadcast', 'database'], $logs->pluck('channel')->sort()->values()->all());
        $this->assertTrue($logs->every(fn ($log) => $log->status === 'sent'));
        $this->assertSame('d@test-notiflog-creada.test', $logs->first()->recipient);
    }

    public function test_ruta_asignada_notifica_al_mensajero_sin_mail(): void
    {
        $tenant = $this->createTenant('test-notiflog-ruta');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-ruta.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuia();

        (new RecordGuiaEventoAction)->asignarCourier($guia, $mensajero->id);

        $this->assertSame(1, $mensajero->notifications()->count());
        // La notificación de creación (despachadores) no cuenta acá -- se filtra
        // por destinatario para quedarse solo con la del mensajero asignado.
        $soloAsignacion = NotificationLog::where('guia_id', $guia->id)->where('recipient', $mensajero->email)->pluck('channel')->sort()->values()->all();
        $this->assertSame(['broadcast', 'database'], $soloAsignacion);
        $this->assertNotContains('mail', $soloAsignacion);
    }

    public function test_paquete_en_camino_no_va_a_la_bandeja_pero_entregado_si(): void
    {
        $tenant = $this->createTenant('test-notiflog-matriz');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-matriz.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuia(['courier_id' => $mensajero->id]);

        $accion = new RecordGuiaEventoAction;
        $accion->handle($guia, ['estado' => 'RUT']);
        $enEstado = fn (string $estado) => $mensajero->notifications()->get()->filter(fn ($n) => $n->data['estado'] === $estado)->count();
        $this->assertSame(0, $enEstado('RUT'));
        $this->assertSame(
            0,
            NotificationLog::where('guia_id', $guia->id)->where('recipient', $mensajero->email)->where('channel', 'database')->count(),
            '"Paquete en camino" no va a la bandeja (database) por la matriz del charter.',
        );

        $accion->handle($guia, ['estado' => 'ENT']);
        $this->assertSame(1, $enEstado('ENT'));
        $this->assertSame(
            1,
            NotificationLog::where('guia_id', $guia->id)->where('recipient', $mensajero->email)->where('channel', 'database')->count(),
            '"Entregado" si va a la bandeja -- aca la matriz vuelve a pedir los 3 canales.',
        );
    }

    public function test_liquidacion_aprobada_notifica_al_mensajero_y_queda_sin_guia_id(): void
    {
        $tenant = $this->createTenant('test-notiflog-settle');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-notiflog-settle.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $admin = User::create(['name' => 'A', 'email' => 'a@test-notiflog-settle.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');

        // Directo a ENT sin pasar por RecordGuiaEventoAction -- a propósito, para
        // no disparar GuiaStatusChanged (y su notificación) acá: este test mide
        // solo la notificación de la liquidación aprobada, no la del tracking.
        $guia = $this->crearGuia(['courier_id' => $mensajero->id, 'payment_type' => 'cod', 'cod_amount' => 40]);
        $guia->update(['estado' => 'ENT']);

        $settlement = (new CreateSettlementAction)->handle([
            'courier_id' => $mensajero->id,
            'period_start' => now()->subDay()->toDateString(),
            'period_end' => now()->addDay()->toDateString(),
        ]);
        (new ApproveSettlementAction)->handle($settlement);

        $this->assertSame(1, $mensajero->notifications()->count());

        $logs = NotificationLog::whereNull('guia_id')->get();
        $this->assertSame(['broadcast', 'database', 'mail'], $logs->pluck('channel')->sort()->values()->all());
        $this->assertTrue($logs->every(fn ($log) => $log->status === 'sent'));
    }
}
