<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Excepcion;
use App\Models\Jornada;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-16 Cierre de jornada y MSG-18 Sincronización. */
class CierreTest extends StageAdminTestCase
{
    public function test_a_las_21_de_la_paz_la_jornada_sigue_siendo_la_de_hoy(): void
    {
        // Lunes 30/11/2026 21:00 en La Paz = martes 1/12 01:00 UTC.
        $this->travelTo(Carbon::parse('2026-12-01 01:00:00'));
        $this->empresa('test-msg-jornada-noche');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-11-30', 'inicio' => now()->subHours(12), 'km_inicio' => 100, 'estado' => 'ABIERTA']);
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $this->como($t)->postJson("{$this->base}/jornada/finalizar", ['km_fin' => 150])->assertOk()->assertJsonPath('data.jornada.km_fin', 150);
        $this->como($t)->postJson("{$this->base}/jornada/arqueo", ['importe_entregado' => 0])->assertCreated();
    }

    public function test_descarga_efectivo_kilometraje_y_resumen_del_dia(): void
    {
        // Martes 1/12/2026 18:00 en La Paz (22:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 22:00:00'));
        $this->empresa('test-msg-cierre');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $j = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now()->subHours(10), 'km_inicio' => 1000, 'estado' => 'ABIERTA']);
            $ruta = Ruta::create(['jornada_id' => $j->id, 'user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'estado' => 'EN_CURSO', 'publicada_en' => now()->subHours(9)->format('Y-m-d H:i:s')]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = function ($nombre, $estado) use ($cliente, $scz) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => [['peso_kg' => 1]]]);
                DB::table('guia')->where('id', $g->id)->update(['estado' => $estado]);
                DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => $estado]);

                return $g;
            };
            [$g1, $g2, $g3, $g4] = [$guia('Entregada', 'ENT'), $guia('Fallida', 'NEN'), $guia('NoVisitada', 'RUT'), $guia('Recogida', 'REC')];
            foreach ([[$g1, 'COMPLETADA'], [$g2, 'FALLIDA'], [$g3, 'EN_CAMINO']] as $i => [$g, $estado]) {
                Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $moto, 'estado' => $estado,
                    'punto' => [-63.18, -17.78], 'atendida_en' => $estado !== 'EN_CAMINO' ? now()->subHours(2)->format('Y-m-d H:i:s') : null]);
            }
            foreach ([['FLETE', 85], ['COD', 150]] as [$concepto, $importe]) {
                Pago::create(['cliente_id' => $cliente->id, 'guia_id' => $g1->id, 'concepto' => $concepto, 'medio' => 'EFECTIVO', 'importe' => $importe,
                    'estado' => 'CONFIRMADO', 'cobrado_por' => $moto, 'jornada_id' => $j->id, 'sucursal_id' => $scz->id, 'pagado_en' => now()]);
            }
            $sol = fn ($estado) => SolicitudRecojo::create(['cliente_id' => $cliente->id, 'sucursal_id' => $scz->id, 'estado' => $estado,
                'direccion_id' => Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'C', 'punto' => [-63.19, -17.79]])->id,
                'ventana_desde' => '2026-12-01 10:00:00', 'ventana_hasta' => '2026-12-01 12:00:00', 'aceptada_por' => $moto]);
            $hecho = $sol('RECOGIDA');
            DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $hecho->id, 'guia_id' => $g4->id]);
            Tarea::create(['tipo' => 'RECOJO', 'solicitud_id' => $hecho->id, 'user_id' => $moto, 'estado' => 'COMPLETADA', 'punto' => [-63.19, -17.79],
                'atendida_en' => now()->subHours(3)->format('Y-m-d H:i:s')]);
            $pendiente = $sol('ASIGNADA');
            Tarea::create(['tipo' => 'RECOJO', 'solicitud_id' => $pendiente->id, 'user_id' => $moto, 'estado' => 'ASIGNADA', 'punto' => [-63.19, -17.79]]);
            $c = fn ($g) => Pieza::where('guia_id', $g->id)->value('codigo');

            return ['j' => $j->id, 'p1' => $c($g1), 'p2' => $c($g2), 'p3' => $c($g3), 'p4' => $c($g4), 'p3id' => Pieza::where('guia_id', $g3->id)->value('id'),
                'g3' => $g3->id, 'sol' => $pendiente->id];
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $c = "{$this->base}/mensajero/cierre";

        // Paso 1 y 3: lo que vuelve a la oficina y el efectivo por concepto.
        $this->como($t)->getJson($c)->assertOk()
            ->assertJsonCount(2, 'data.pendientes.no_entregadas')->assertJsonCount(1, 'data.pendientes.recogidas')
            ->assertJsonPath('data.pendientes.tareas_sin_atender', 2)->assertJsonPath('data.descarga.texto', '0 de 3')
            ->assertJsonPath('data.efectivo.por_concepto', ['COD' => 150, 'FLETE' => 85])->assertJsonPath('data.efectivo.total', 235);

        // Paso 2: descarga.
        $leer = fn ($codigo) => $this->como($t)->postJson("{$c}/descarga", ['codigo' => $codigo]);
        $leer($f['p2'])->assertOk()->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.descarga.texto', '1 de 3');
        $leer($f['p2'])->assertJsonPath('data.resultado', 'DUPLICADA');
        $leer($f['p1'])->assertJsonPath('data.resultado', 'AJENA');
        $leer($f['p4'])->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.descarga.texto', '2 de 3');
        // Quedan en el minidespacho de recolección: vuelven al almacén cuando la oficina lo recibe (LOG-19).
        $this->tenant->run(fn () => $this->assertSame(['NEN', 'REC'], [Pieza::where('codigo', $f['p2'])->value('estado'), Pieza::where('codigo', $f['p4'])->value('estado')]));
        tenancy()->end();

        // Cerrar: lo no leído pide motivo; km no menor al inicial; el efectivo hace falta.
        $this->como($t)->postJson("{$c}/cerrar", ['km_fin' => 1045, 'importe_entregado' => 235])->assertUnprocessable()->assertJsonValidationErrors('faltantes');
        $faltante = [['pieza_id' => $f['p3id'], 'motivo' => 'Se la dejé al supervisor']];
        $this->como($t)->postJson("{$c}/cerrar", ['km_fin' => 900, 'importe_entregado' => 235, 'faltantes' => $faltante])->assertUnprocessable()->assertJsonValidationErrors('km_fin');
        $this->como($t)->postJson("{$c}/cerrar", ['km_fin' => 1045, 'faltantes' => $faltante])->assertUnprocessable()->assertJsonValidationErrors('importe_entregado');
        $this->como($t)->postJson("{$c}/cerrar", ['km_fin' => 1045, 'faltantes' => $faltante, 'denominaciones' => ['200' => 1, '20' => 1, '10' => 1, 'monedas' => 3]])
            ->assertOk()->assertJsonPath('data.entregas', 1)->assertJsonPath('data.fallidas', 1)->assertJsonPath('data.recojos', 1)->assertJsonPath('data.km', 45)
            ->assertJsonPath('data.efectivo.esperado', 235)->assertJsonPath('data.efectivo.entregado', 233)
            ->assertJsonPath('data.efectivo.diferencia', fn ($d) => abs((float) $d) === 2.0)->assertJsonPath('data.efectivo.estado', 'DECLARADO');
        $this->tenant->run(function () use ($f) {
            $this->assertSame('CERRADA', Jornada::find($f['j'])->estado);
            $this->assertSame('NO_VISITADA', Tarea::where('guia_id', $f['g3'])->value('observaciones'));
            $this->assertSame('PUBLICADA', SolicitudRecojo::find($f['sol'])->estado);
            $md = DB::table('minidespacho')->where('tipo', 'RECOLECCION')->first();
            $this->assertSame(['LISTO', 2], [$md->estado, DB::table('minidespacho_item')->where('minidespacho_id', $md->id)->count()]);
            $this->assertNotNull($md->arqueo_id);
            $this->assertSame(1, Excepcion::where('pieza_id', $f['p3id'])->count());
        });
        tenancy()->end();
        $this->como($t)->getJson($c)->assertUnprocessable()->assertJsonValidationErrors('jornada');

        // MSG-18: lo que recibió el servidor hoy.
        $this->como($t)->getJson("{$this->base}/mensajero/sincronizacion")->assertOk()
            ->assertJsonPath('data.recibido_hoy.lecturas', 4)->assertJsonPath('data.jornada_abierta', false)
            ->assertJsonPath('data.ultima_sincronizacion', fn ($u) => $u !== null);
    }
}
