<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Reclamo;
use App\Models\ReclamoDocumento;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-15 Incidencias y reclamos: tablero kanban y detalle. */
class ReclamosTableroTest extends StageAdminTestCase
{
    public function test_tablero_kanban_y_detalle_del_reclamo(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 14:00:00'));
        $this->empresa('test-log-reclamos');
        $this->usuario('admin@log.test');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre, 'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x']);
            [$scz, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('LPB', 'LPZ', 'La Paz')];
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN']);
            $guia = fn ($s, $ciudad) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $s->id,
                'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => $ciudad, 'destination_city' => $ciudad, 'piezas' => [['peso_kg' => 1]]]);
            $g = $guia($scz, 'Santa Cruz');
            $otra = $guia($lpz, 'La Paz');
            $n = 0;
            $reclamo = function ($g, $estado, $plazo, $extra = []) use ($cliente, &$n) {
                $r = Reclamo::create(['numero' => ++$n, 'guia_id' => $g->id, 'cliente_id' => $cliente->id, 'tipo' => 'DANO', 'descripcion' => 'Llegó golpeado',
                    'monto_reclamado' => 150, 'estado' => $estado, 'plazo_respuesta' => $plazo] + $extra);

                return $r->id;
            };
            $ids = [
                'recibido' => $reclamo($g, 'RECIBIDO', '2026-12-13'),
                'revision' => $reclamo($g, 'EN_REVISION', '2026-12-09'),
                'aprobado' => $reclamo($g, 'APROBADO', '2026-12-15', ['monto_aprobado' => 100]),
                'rechazado' => $reclamo($g, 'RECHAZADO', '2026-12-05'),
                'pagado_viejo' => $reclamo($g, 'PAGADO', '2026-10-20'),
                'otra' => $reclamo($otra, 'RECIBIDO', '2026-12-20'),
            ];
            DB::table('reclamo')->where('id', $ids['pagado_viejo'])->update(['created_at' => '2026-10-10 10:00:00']);
            ReclamoDocumento::create(['reclamo_id' => $ids['recibido'], 'tipo' => 'FOTO', 'url' => 'reclamos/x/foto.jpg', 'nombre' => 'foto.jpg', 'mime' => 'image/jpeg', 'autor_tipo' => 'CLIENTE']);

            return $ids + ['scz' => $scz->id];
        });
        tenancy()->end();
        $t = $this->token('admin@log.test');
        $u = "{$this->base}/log/reclamos";

        // Kanban de SCZ: cinco columnas; pagados de más de 30 días y los de otra sucursal, no.
        $this->como($t)->getJson("{$u}/tablero?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.estado', 'RECIBIDO')->assertJsonCount(1, 'data.0.tarjetas')->assertJsonPath('data.0.tarjetas.0.dias_restantes', 3)
            ->assertJsonPath('data.1.tarjetas.0.dias_restantes', -1)
            ->assertJsonPath('data.2.tarjetas.0.monto', 100)->assertJsonPath('data.2.tarjetas.0.dias_restantes', null)
            ->assertJsonCount(1, 'data.3.tarjetas')->assertJsonCount(0, 'data.4.tarjetas');
        $this->como($t)->getJson("{$u}/tablero")->assertJsonCount(2, 'data.0.tarjetas');

        // Detalle: reclamo, evidencias del cliente, guía con su tracking.
        $this->como($t)->getJson("{$u}/{$f['recibido']}")->assertOk()
            ->assertJsonPath('data.reclamo.estado.codigo', 'RECIBIDO')->assertJsonPath('data.evidencias.0.nombre', 'foto.jpg')
            ->assertJsonPath('data.tracking.0.estado', 'REC')->assertJsonPath('data.seguro', null);

        // Mover la tarjeta = la acción de la bandeja.
        $this->como($t)->postJson("{$this->base}/admin/reclamos/{$f['recibido']}/revisar")->assertOk();
        $this->como($t)->getJson("{$u}/tablero?sucursal_id={$f['scz']}")->assertJsonCount(0, 'data.0.tarjetas')->assertJsonCount(2, 'data.1.tarjetas');

        // Pagar a la cuenta corriente: solo si el cliente es de crédito; queda un abono por el monto aprobado.
        $this->como($t)->postJson("{$this->base}/admin/reclamos/{$f['aprobado']}/pagar", ['a_cuenta_corriente' => true])->assertUnprocessable()
            ->assertJsonValidationErrors('a_cuenta_corriente');
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 1000, 'dias_credito' => 30]));
        tenancy()->end();
        $this->como($t)->postJson("{$this->base}/admin/reclamos/{$f['aprobado']}/pagar", ['a_cuenta_corriente' => true])->assertOk()
            ->assertJsonPath('data.estado.codigo', 'PAGADO')->assertJsonPath('data.timeline', fn ($tl) => str_contains(collect($tl)->last()['texto'], 'cuenta corriente'));
        $this->tenant->run(fn () => $this->assertEquals(-100, DB::table('cuenta_corriente_mov')->where('tipo', 'ABONO')->value('importe')));
        tenancy()->end();

        $this->como($this->token('caja@log.test'))->getJson("{$u}/tablero")->assertForbidden()->assertJsonPath('permiso', 'reclamo.gestionar');
    }
}
