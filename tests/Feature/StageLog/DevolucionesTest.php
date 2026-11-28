<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-14 Devoluciones y custodia. */
class DevolucionesTest extends StageAdminTestCase
{
    public function test_devoluciones_custodia_cargo_retiro_y_vencimiento(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-devoluciones');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre, 'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x']);
            [$scz, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('LPB', 'LPZ', 'La Paz')];
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN']);
            $guia = function ($nombre, $estado, $intentos = 0, ?string $motivo = null) use ($cliente, $scz, $lpz) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'Av. 6 de Agosto', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'piezas' => [['peso_kg' => 1]]]);
                DB::table('guia')->where('id', $g->id)->update(['estado' => $estado, 'intentos_entrega' => $intentos]);
                DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => $estado]);
                if ($motivo) {
                    DB::table('intento_entrega')->insert(['modo' => 'VENTANILLA', 'sucursal_id' => $lpz->id, 'guia_id' => $g->id, 'resultado' => 'FALLIDO', 'receptor_doc' => 'x',
                        'motivo_id' => DB::table('motivo_no_entrega')->where('codigo', $motivo)->value('id'), 'ocurrido_en' => now()]);
                }

                return ['id' => $g->id, 'numero' => $g->numero, 'codigo' => Pieza::where('guia_id', $g->id)->value('codigo')];
            };

            return ['scz' => $scz->id, 'lpz' => $lpz->id,
                'agotada' => $guia('Agotada', 'NEN', 3, 'AUS'), 'rechazada' => $guia('Rechaza', 'NEN', 1, 'REH'), 'ausente' => $guia('Ausente', 'NEN', 1, 'AUS'),
                'retira' => $guia('Retira', 'ALD'), 'destruir' => $guia('Destruir', 'ALD'), 'vence' => $guia('Vence', 'ALD')];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $d = "{$this->base}/log/devoluciones";

        // En devolución: intentos agotados y rechazada (la de 1 intento por ausencia, no).
        $this->como($t)->getJson("{$d}?sucursal_id={$f['lpz']}")->assertOk()->assertJsonCount(2, 'data.en_devolucion.por_devolver')
            ->assertJsonPath('data.en_devolucion.por_devolver.0.numero', $f['agotada']['numero'])
            ->assertJsonPath('data.en_devolucion.por_devolver.1.motivo', 'Destinatario rechaza el envío');
        $ret = $this->como($t)->postJson("{$d}/guias/{$f['agotada']['id']}/iniciar", ['motivo' => 'Tres intentos sin éxito'])->assertCreated()
            ->assertJsonPath('data.original.estado', 'DEV')->assertJsonPath('data.retorno.para', 'Kantuta')->json('data.retorno');
        $this->como($t)->postJson("{$d}/guias/{$f['agotada']['id']}/iniciar", ['motivo' => 'x'])->assertUnprocessable();
        $this->tenant->run(function () use ($f, $ret) {
            $r = Guia::find($ret['id']);
            $this->assertTrue($r->es_retorno);
            $this->assertSame([$f['agotada']['id'], $f['lpz'], $f['scz']], [$r->guia_original_id, $r->sucursal_origen_id, $r->sucursal_destino_id]);
        });
        tenancy()->end();
        $this->como($t)->getJson("{$d}?sucursal_id={$f['lpz']}")->assertJsonCount(1, 'data.en_devolucion.por_devolver')
            ->assertJsonPath('data.en_devolucion.en_curso.0.retorno.numero', $ret['numero']);

        // Custodia: 30 días, prórroga y cargo por almacenaje (3 días gratis, Bs 5 por día).
        $cus = $this->como($t)->postJson("{$d}/custodia", ['sucursal_id' => $f['lpz'], 'numero' => $f['retira']['numero']])->assertCreated()
            ->assertJsonPath('data.custodia.vence', '2026-12-31')->assertJsonPath('data.custodia.cargo_acumulado', 0)->json('data.custodia.id');
        $this->como($t)->postJson("{$d}/custodia", ['sucursal_id' => $f['lpz'], 'numero' => $f['retira']['numero']])->assertUnprocessable();
        $this->como($t)->postJson("{$d}/custodia/{$cus}/extender", ['dias' => 10, 'motivo' => 'Viene la semana próxima'])->assertOk()
            ->assertJsonPath('data.custodia.vence', '2027-01-10')->assertJsonPath('data.custodia.prorrogas', 1);
        $destruir = $this->como($t)->postJson("{$d}/custodia", ['sucursal_id' => $f['lpz'], 'numero' => $f['destruir']['numero'], 'accion_al_vencer' => 'DESTRUIR'])->assertCreated()->json('data.custodia.id');
        $this->como($t)->postJson("{$d}/custodia", ['sucursal_id' => $f['lpz'], 'numero' => $f['vence']['numero']])->assertCreated();
        $this->como($t)->postJson("{$d}/custodia/{$destruir}/cerrar", ['accion' => 'DESTRUIR'])->assertUnprocessable();

        // A los 10 días: cargo de 7 días; retiro en sucursal (ventanilla) cierra la custodia.
        $this->travel(10)->days();
        $t = $this->token('desp@log.test');
        $this->como($t)->getJson("{$d}?sucursal_id={$f['lpz']}")->assertJsonCount(3, 'data.en_custodia')
            ->assertJsonPath('data.en_custodia.0.dias_en_custodia', 10)->assertJsonPath('data.en_custodia.0.cargo_acumulado', 35);
        // El almacenaje se cobra al retirar (efectivo con cambio) y se factura; entra a la caja del mostrador.
        $retiro = ['receptor_nombre' => 'Retira', 'receptor_doc' => '1234567', 'piezas' => [$f['retira']['codigo']]];
        $this->como($t)->postJson("{$d}/custodia/{$cus}/retiro", $retiro)->assertUnprocessable()->assertJsonValidationErrors('cobro.medio');
        $this->como($t)->postJson("{$d}/custodia/{$cus}/retiro", $retiro + ['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50]])
            ->assertOk()->assertJsonPath('data.estado', 'ENT')->assertJsonPath('data.cambio', 15)
            ->assertJsonPath('data.custodia.estado', 'RETIRADA')->assertJsonPath('data.custodia.cargo', 35);
        $this->tenant->run(function () use ($f) {
            $this->assertEquals(35, DB::table('guia_cargo')->where('guia_id', $f['retira']['id'])->where('concepto', 'ALMACENAJE')->value('importe'));
            $pago = DB::table('pago')->where('guia_id', $f['retira']['id'])->first();
            $this->assertSame(['ALMACENAJE', 'EFECTIVO'], [$pago->concepto, $pago->medio]);
            $this->assertEquals(35, $pago->importe);
            $this->assertEquals(35, DB::table('factura_guia')->where('guia_id', $f['retira']['id'])->value('importe'));
        });
        tenancy()->end();

        // Vencidas (día 31): DEVOLVER se devuelve solo; DESTRUIR queda por confirmar.
        $this->travel(21)->days();
        $this->tenant->run(function () {
            Artisan::call('custodia:vencer');
            $this->assertStringContainsString('1 devuelta(s), 1 por confirmar', Artisan::output());
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $this->como($t)->postJson("{$d}/custodia/{$destruir}/cerrar", ['accion' => 'DESTRUIR', 'observaciones' => 'Mercadería vencida'])->assertOk()
            ->assertJsonPath('data.custodia.estado', 'DESTRUIDA')->assertJsonPath('data.custodia.guia_estado', 'ANU');
        $this->tenant->run(fn () => $this->assertSame('DEV', Guia::find($f['vence']['id'])->estado));
        tenancy()->end();

        $this->como($this->token('caja@log.test'))->getJson("{$d}?sucursal_id={$f['lpz']}")->assertForbidden()->assertJsonPath('permiso', 'devolucion.gestionar');
    }
}
