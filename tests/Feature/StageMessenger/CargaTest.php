<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Excepcion;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-05 Recepción física del minidespacho de reparto (sin armar por la oficina) y cómo se ve en LOG-18. */
class CargaTest extends StageAdminTestCase
{
    public function test_recepcion_fisica_faltantes_y_vista_en_log18(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $this->empresa('test-msg-carga');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $this->usuario('desp@msg.test', 'despachador');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            $jornada = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'publicada_en' => now()->format('Y-m-d H:i:s')]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guias = [];
            foreach ([['Uno', 2], ['Dos', 1], ['Tres', 1], ['Cuatro', 1]] as $i => [$nombre, $n]) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => array_fill(0, $n, ['peso_kg' => 1])]);
                if ($i < 3) {
                    Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $moto, 'estado' => 'ASIGNADA', 'punto' => [-63.18, -17.78]]);
                }
                $guias[] = ['id' => $g->id, 'p' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get(['id', 'codigo'])->toArray()];
            }

            return ['scz' => $scz->id, 'ruta' => $ruta->id, 'g' => $guias];
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $c = "{$this->base}/mensajero/carga";
        [$g1, $g2, $g3, $ajena] = $f['g'];

        // La oficina no lo armó: el minidespacho lleva las 4 piezas de las 3 paradas de la ruta.
        $this->como($t)->getJson($c)->assertOk()->assertJsonPath('data.texto', '0 de 4 piezas cargadas')->assertJsonCount(3, 'data.pendientes')
            ->assertJsonPath('data.pendientes.0.orden', 1)->assertJsonCount(2, 'data.pendientes.0.piezas');
        $leer = fn ($codigo) => $this->como($t)->postJson("{$c}/lecturas", ['codigo' => $codigo]);
        $leer($g1['p'][0]['codigo'])->assertOk()->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.texto', '1 de 4 piezas cargadas');
        $leer($g1['p'][0]['codigo'])->assertJsonPath('data.resultado', 'DUPLICADA')->assertJsonPath('data.mensaje', 'Ya leída');
        $leer($ajena['p'][0]['codigo'])->assertJsonPath('data.resultado', 'AJENA')->assertJsonPath('data.mensaje', 'No es de tu minidespacho');
        $leer('NADA-1')->assertJsonPath('data.resultado', 'DESCONOCIDA');
        $leer($g1['p'][1]['codigo'])->assertJsonPath('data.resultado', 'OK');
        $leer($g2['p'][0]['codigo'])->assertJsonPath('data.texto', '3 de 4 piezas cargadas')->assertJsonCount(1, 'data.pendientes');

        // Salir a ruta: falta g3 → pide motivo.
        $this->como($t)->postJson("{$c}/salir")->assertUnprocessable()->assertJsonValidationErrors('faltantes');
        $this->como($t)->postJson("{$c}/salir", ['faltantes' => [['pieza_id' => $g3['p'][0]['id'], 'motivo' => 'NO_ENCONTRADA']]])->assertOk()
            ->assertJsonPath('data.estado', 'CON_DIFERENCIAS')->assertJsonPath('data.cargadas', 3)->assertJsonPath('data.modo', 'FISICA');
        $leer($g3['p'][0]['codigo'])->assertUnprocessable()->assertJsonValidationErrors('minidespacho');
        $this->tenant->run(function () use ($f, $g1, $g3) {
            $this->assertSame('RUT', Pieza::find($g1['p'][0]['id'])->estado);
            $this->assertSame('EN_CURSO', Ruta::find($f['ruta'])->estado);
            $this->assertSame(['EN_CAMINO', 'CANCELADA'], [Tarea::where('guia_id', $g1['id'])->value('estado'), Tarea::where('guia_id', $g3['id'])->value('estado')]);
            $this->assertSame('SIN_LECTURA', Excepcion::where('pieza_id', $g3['p'][0]['id'])->value('tipo'));
        });
        tenancy()->end();
        $this->como($t)->getJson("{$this->base}/mensajero/hoy")->assertJsonPath('data.resumen.entregas', 2);

        // LOG-18: la fila muestra cómo lo recibió el mensajero (física, a qué hora y con qué diferencias).
        $tDesp = $this->token('desp@msg.test');
        $this->como($tDesp)->getJson("{$this->base}/log/minidespachos?sucursal_id={$f['scz']}&fecha=2026-12-01")->assertOk()
            ->assertJsonPath('data.0.mensajero', 'Moto')->assertJsonPath('data.0.minidespacho.estado', 'CON_DIFERENCIAS')
            ->assertJsonPath('data.0.minidespacho.recepcion.modo', 'FISICA')->assertJsonPath('data.0.minidespacho.recepcion.leidas', 3)
            ->assertJsonPath('data.0.minidespacho.recepcion.faltantes', 1);
        $this->como($tDesp)->getJson($c)->assertForbidden()->assertJsonPath('permiso', 'carga.vehiculo');
    }
}
