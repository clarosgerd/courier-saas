<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Jornada;
use App\Models\Ruta;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Log\RecojosLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-03 Tablero del día, MSG-06 Rutero, MSG-07 Detalle de parada. */
class TareasTest extends StageAdminTestCase
{
    public function test_tablero_rutero_detalle_reordenar_y_avisos(): void
    {
        // Martes 1/12/2026 09:00 en La Paz (13:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 13:00:00'));
        $this->empresa('test-msg-tareas');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $otro = $this->usuario('otro@msg.test', 'mensajero');
        $this->usuario('caja@msg.test', 'cajero');
        $f = $this->tenant->run(function () use ($moto, $otro) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $jornada = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            DB::table('users')->where('id', $moto)->update(['ultima_posicion' => DB::raw("ST_GeogFromText('POINT(-63.182 -17.783)')"), 'ultima_posicion_en' => now()->format('Y-m-d H:i:s')]);
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'estado' => 'PLANIFICADA',
                'publicada_en' => now()->format('Y-m-d H:i:s')]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'celular' => '70011122']);
            $guia = fn ($nombre, $extra = [], $piezas = [['peso_kg' => 1]]) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id,
                'branch_id' => $scz->id, 'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre,
                'recipient_phone' => '71234567', 'recipient_address' => "Calle {$nombre} 10", 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => $piezas] + $extra);
            $g1 = $guia('Uno', ['payment_type' => 'cod', 'cod_amount' => 150], [['peso_kg' => 1], ['peso_kg' => 2]]);
            $g2 = $guia('Dos');
            $g3 = $guia('Tres');
            $tarea = fn ($g, $orden, $lng, $lat, $ventana = null) => Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $orden,
                'user_id' => $moto, 'estado' => 'ASIGNADA', 'punto' => [$lng, $lat], 'eta' => "2026-12-01 0{$orden}:30:00",
                'ventana_desde' => $ventana[0] ?? null, 'ventana_hasta' => $ventana[1] ?? null])->id;
            $t1 = $tarea($g1, 1, -63.185, -17.785, ['2026-12-01 09:00:00', '2026-12-01 12:00:00']);
            $t2 = $tarea($g2, 2, -63.170, -17.770);
            $t3 = $tarea($g3, 3, -63.160, -17.760, ['2026-12-01 08:00:00', '2026-12-01 08:45:00']);
            // Un recojo asignado.
            $dir = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Av. 6 de Agosto', 'numero' => '2100', 'referencia' => 'Portón verde', 'punto' => [-63.19, -17.79]]);
            $sol = SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $dir->id, 'sucursal_id' => $scz->id, 'ventana_desde' => '2026-12-01 16:00:00',
                'ventana_hasta' => '2026-12-01 17:00:00', 'piezas_estimadas' => 4]);
            $tr = app(RecojosLog::class)->asignar($sol, User::find($moto), User::find($moto))->id;
            // Una tarea de otro mensajero.
            $ajena = Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g2->id, 'user_id' => $otro, 'estado' => 'ASIGNADA', 'punto' => [-63.1, -17.7]])->id;

            return compact('t1', 't2', 't3', 'tr', 'ajena') + ['ruta' => $ruta->id, 'g3' => $g3->id, 'g3n' => $g3->numero];
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $m = "{$this->base}/mensajero";

        // MSG-03: tablero del día.
        $this->como($t)->getJson("{$m}/hoy")->assertOk()
            ->assertJsonPath('data.resumen', ['entregas' => 3, 'recojos' => 1, 'completadas' => 0, 'fallidas' => 0, 'progreso_pct' => 0])
            ->assertJsonPath('data.entregas.0.tarea_id', $f['t1'])->assertJsonPath('data.entregas.0.chips', [['tipo' => 'COD', 'monto' => 150]])
            ->assertJsonPath('data.entregas.0.ventana', '09:00–12:00')->assertJsonPath('data.entregas.0.piezas', 2)
            ->assertJsonPath('data.entregas.2.en_riesgo', true)
            ->assertJsonPath('data.recojos.0.nombre', 'Tienda Kantuta')->assertJsonPath('data.recojos.0.piezas', 4)
            ->assertJsonPath('data.avisos', [])->assertJsonPath('data.efectivo_del_dia', 0);

        // MSG-07: detalle de parada (entrega y recojo); la de otro mensajero no.
        $this->como($t)->getJson("{$m}/tareas/{$f['t1']}")->assertOk()
            ->assertJsonPath('data.destinatario.celular', '71234567')->assertJsonPath('data.cobros', [['concepto' => 'COD', 'nombre' => 'Valor de la mercadería contra entrega', 'importe' => 150]])
            ->assertJsonCount(2, 'data.piezas_detalle')->assertJsonPath('data.radio_pod_m', fn ($v) => is_int($v))->assertJsonPath('data.direccion_completa.texto', 'Calle Uno 10');
        $this->como($t)->getJson("{$m}/tareas/{$f['tr']}")->assertOk()->assertJsonPath('data.tipo', 'RECOJO')
            ->assertJsonPath('data.direccion_completa.referencia', 'Portón verde')->assertJsonPath('data.cliente.celular', '70011122');
        $this->como($t)->getJson("{$m}/tareas/{$f['ajena']}")->assertNotFound()->assertJsonPath('codigo', 'NO_ES_TUYA');

        // MSG-06: rutero; reordenar a mano (todas las pendientes, con motivo) y recalcular.
        $this->como($t)->getJson("{$m}/ruta")->assertOk()->assertJsonCount(3, 'data.paradas')->assertJsonPath('data.siguiente', $f['t1']);
        $this->como($t)->postJson("{$m}/ruta/orden", ['tarea_ids' => [$f['t2'], $f['t1']], 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('tarea_ids');
        $this->como($t)->postJson("{$m}/ruta/orden", ['tarea_ids' => [$f['t2'], $f['t1'], $f['t3']], 'motivo' => 'Calle cerrada'])->assertOk()
            ->assertJsonPath('data.paradas.0.tarea_id', $f['t2'])->assertJsonPath('data.paradas.0.orden', 1)->assertJsonPath('data.siguiente', $f['t2'])
            ->assertJsonPath('data.paradas.0.eta', fn ($eta) => $eta >= '09:00');
        $this->tenant->run(fn () => $this->assertSame('Calle cerrada', Ruta::find($f['ruta'])->reordenada_motivo));
        tenancy()->end();
        $clave = (string) Str::uuid();
        $this->como($t)->withHeader('Idempotency-Key', $clave)->postJson("{$m}/ruta/recalcular")->assertOk()->assertJsonCount(3, 'data.paradas');
        $this->como($t)->withHeader('Idempotency-Key', $clave)->postJson("{$m}/ruta/recalcular")->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->withoutHeader('Idempotency-Key');

        // Aviso: el destinatario de g3 pasó la entrega a mañana → "Entendido" la saca de la ruta.
        $this->tenant->run(fn () => DB::table('solicitud_cambio_entrega')->insert(['guia_id' => $f['g3'], 'tipo' => 'FECHA', 'canal' => 'CALLCENTER',
            'nueva_fecha' => '2026-12-02', 'estado' => 'APLICADA']));
        tenancy()->end();
        $this->como($t)->getJson("{$m}/hoy")->assertJsonPath('data.avisos.0.tarea_id', $f['t3'])
            ->assertJsonPath('data.avisos.0.texto', "El destinatario cambió la fecha: retira la guía {$f['g3n']} de tu ruta");
        $this->como($t)->postJson("{$m}/tareas/{$f['t1']}/entendido")->assertUnprocessable();
        $this->como($t)->postJson("{$m}/tareas/{$f['t3']}/entendido")->assertOk()
            ->assertJsonPath('data.resumen.entregas', 2)->assertJsonPath('data.avisos', []);

        // Permisos: el cajero no usa la app del mensajero.
        $this->como($this->token('caja@msg.test'))->getJson("{$m}/hoy")->assertForbidden()->assertJsonPath('permiso', 'tareas.ejecutar');
    }
}
