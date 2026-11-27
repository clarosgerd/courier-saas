<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contenedor;
use App\Models\Despacho;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\Itinerario;
use App\Models\Pieza;
use App\Models\ReglaExcepcion;
use App\Models\Transportista;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-09 Despachos y manifiestos, LOG-10 Recepción y desconsolidación. */
class DespachosTest extends StageAdminTestCase
{
    public function test_despacho_recepcion_teorica_y_fisica_desconsolidacion_y_transbordo(): void
    {
        Storage::fake('local');
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-despachos');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre, $hub = false) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x', 'es_hub_transito' => $hub]);
            [$scz, $cbb, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('CBB', 'CBB', 'Cochabamba', true), $b('LPB', 'LPZ', 'La Paz')];
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            $it = fn ($o, $d, $sal, $corte, $min) => Itinerario::create(['transportista_id' => $t->id, 'sucursal_origen_id' => $o->id, 'sucursal_destino_id' => $d->id,
                'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => $sal, 'hora_corte' => $corte, 'minutos_transito' => $min, 'vigente_desde' => '2026-01-01', 'costo' => 500]);
            $sczCbb = $it($scz, $cbb, '18:00', '16:30', 480);
            $cbbLpz = $it($cbb, $lpz, '08:00', '07:00', 420);
            // Reglas de excepción de la recepción (LOG-02).
            ReglaExcepcion::create(['codigo' => 'FALTANTE', 'tipo' => 'FALTANTE_MANIFIESTO', 'descripcion' => 'Faltante', 'severidad' => 'ALTA', 'parametros' => []]);
            ReglaExcepcion::create(['codigo' => 'SOBRANTE', 'tipo' => 'SOBRANTE', 'descripcion' => 'Sobrante', 'severidad' => 'MEDIA', 'parametros' => []]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = fn ($d, $piezas = [['peso_kg' => 1]]) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id,
                'branch_id' => $scz->id, 'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => $d, 'piezas' => $piezas]);
            $codigos = fn (Guia $g) => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo')->all();
            $g1 = $guia('La Paz', [['peso_kg' => 2], ['peso_kg' => 3]]);
            [$g2, $g3, $g4, $g5] = [$guia('Cochabamba'), $guia('La Paz'), $guia('La Paz'), $guia('Cochabamba')];

            return ['scz' => $scz->id, 'cbb' => $cbb->id, 'lpz' => $lpz->id, 'sczCbb' => $sczCbb->id, 'cbbLpz' => $cbbLpz->id, 'transportista' => $t->id,
                'g1' => $g1->id, 'g3' => $g3->id, 'p1' => $codigos($g1), 'p2' => $codigos($g2)[0], 'p3' => $codigos($g3)[0], 'p4' => $codigos($g4)[0], 'p5' => $codigos($g5)[0]];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $base = "{$this->base}/log";
        foreach ([...$f['p1'], $f['p2'], $f['p3'], $f['p5']] as $codigo) {
            $this->como($t)->postJson("{$base}/lecturas", ['sucursal_id' => $f['scz'], 'modo' => 'LLEGADA', 'codigo' => $codigo])->assertJsonPath('data.resultado', 'OK');
        }
        // Una saca al hub CBB con las piezas que van por ahí.
        $saca = $this->como($t)->postJson("{$base}/contenedores", ['sucursal_id' => $f['scz'], 'sucursal_destino_id' => $f['cbb'], 'tipo' => 'SACA'])->json('data');
        foreach ([...$f['p1'], $f['p2']] as $codigo) {
            $this->como($t)->postJson("{$base}/contenedores/{$saca['id']}/piezas", ['codigo' => $codigo])->assertOk();
        }

        // LOG-09: despacho SCZ → CBB por el tramo de hoy 18:00.
        $d1 = $this->como($t)->postJson("{$base}/despachos", ['sucursal_id' => $f['scz'], 'transportista_id' => $f['transportista'], 'itinerario_id' => $f['sczCbb'],
            'salida_en' => '2026-12-01 18:00', 'guia_transportista' => 'TCO-5521'])->assertCreated()
            ->assertJsonPath('data.destino', 'CBB')->assertJsonPath('data.llegada_estimada', '2026-12-02 02:00')->assertJsonPath('data.costo', 500)
            ->assertJsonPath('data.estado', 'ABIERTO')->json('data');
        $items = "{$base}/despachos/{$d1['id']}/items";
        $this->como($t)->postJson($items, ['codigo' => $saca['codigo']])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($t)->postJson("{$base}/contenedores/{$saca['id']}/cerrar", ['precinto' => 'PR-1'])->assertOk();
        $this->como($t)->postJson($items, ['codigo' => $f['p1'][0]])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', fn ($m) => str_contains($m, 'leé el contenedor'));
        $this->como($t)->postJson($items, ['codigo' => $saca['codigo']])->assertOk()->assertJsonPath('data.agregado.tipo', 'CONTENEDOR');
        $this->como($t)->postJson($items, ['codigo' => $f['p3']])->assertOk()->assertJsonPath('data.agregado.tipo', 'PIEZA');
        $this->como($t)->postJson($items, ['codigo' => $f['p5']])->assertOk();
        $this->como($t)->postJson($items, ['codigo' => $f['p3']])->assertUnprocessable()->assertJsonPath('errors.codigo.0', 'La pieza ya está en un despacho.');
        $this->como($t)->postJson($items, ['codigo' => 'NADA-1'])->assertUnprocessable();
        // Un manifiesto por destino final: CBB (se queda) y LPZ (sigue).
        $det = $this->como($t)->getJson("{$base}/despachos/{$d1['id']}")->assertOk()->assertJsonCount(2, 'data.manifiestos')
            ->assertJsonPath('data.piezas', 5)->assertJsonPath('data.contenedores', 1)
            ->assertJsonPath('data.manifiestos.0.destino.abreviatura', 'CBB')->assertJsonPath('data.manifiestos.0.se_queda', true)
            ->assertJsonPath('data.manifiestos.0.contenedores.0.piezas', 3)->assertJsonPath('data.manifiestos.1.destino.abreviatura', 'LPZ')
            ->json('data');
        $this->como($t)->getJson("{$base}/despachos?sucursal_id={$f['scz']}")->assertOk()->assertJsonPath('data.0.numero', $d1['numero'])
            ->assertJsonPath('data.0.peso_kg', 8);

        // Emitir (quién recibe y su firma), manifiesto imprimible y salida.
        $this->como($t)->post("{$base}/despachos/{$d1['id']}/emitir", ['entregado_a' => 'Juan Chofer', 'firma' => UploadedFile::fake()->image('firma.png')],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.manifiestos.0.estado', 'EMITIDO')->assertJsonPath('data.manifiestos.0.firmado', true);
        $this->como($t)->get("{$base}/despachos/{$d1['id']}/manifiesto")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->postJson("{$base}/despachos/{$d1['id']}/salida")->assertOk()->assertJsonPath('data.estado', 'EN_TRANSITO')
            ->assertJsonPath('data.manifiestos.1.estado', 'EN_TRANSITO');
        $this->como($t)->postJson($items, ['codigo' => $f['p4']])->assertUnprocessable()->assertJsonValidationErrors('despacho');
        $this->tenant->run(function () use ($f, $d1) {
            $this->assertSame('DES', Guia::find($f['g1'])->estado);
            $this->assertSame('DESPACHADO', Contenedor::where('codigo', 'CBB-S-000001')->value('estado'));
            $tramo = GuiaTramo::where('guia_id', $f['g1'])->orderBy('orden')->first();
            $this->assertSame(['EN_CURSO', $d1['id']], [$tramo->estado, $tramo->despacho_id]);
        });
        tenancy()->end();

        // LOG-10 en CBB: número inexistente; contar antes de recibir no.
        $this->como($t)->getJson("{$base}/recepciones/999999")->assertNotFound()->assertJsonPath('codigo', 'NO_EXISTE');
        $r = "{$base}/recepciones/{$d1['numero']}";
        $this->como($t)->getJson($r)->assertOk()->assertJsonPath('data.control.esperado', 3);
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $f['p3']])->assertUnprocessable();
        // "Recibir todo": CBB recibido, LPZ para transbordo.
        $this->como($t)->postJson("{$r}/recibir-todo")->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')
            ->assertJsonPath('data.manifiestos.0.estado', 'RECIBIDO')->assertJsonPath('data.manifiestos.1.estado', 'EN_TRANSBORDO');
        $this->como($t)->postJson("{$r}/recibir-todo")->assertUnprocessable()->assertJsonPath('errors.numero.0', "El despacho {$d1['numero']} ya fue recibido.");
        $this->tenant->run(function () use ($f) {
            $this->assertSame('HUB', Pieza::where('codigo', $f['p3'])->value('estado'));
            $this->assertSame('ARR', Pieza::where('codigo', $f['p2'])->value('estado'));
            $this->assertSame('HUB', Pieza::where('codigo', $f['p1'][0])->value('estado'));
            $this->assertSame('COMPLETADO', GuiaTramo::where('guia_id', $f['g1'])->orderBy('orden')->value('estado'));
        });
        tenancy()->end();

        // Contar uno a uno: la saca y la pieza de LPZ; una sobra y otra (p5) falta.
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $saca['codigo']])->assertOk()->assertJsonPath('data.resultado', 'OK');
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $f['p1'][0]])->assertJsonPath('data.resultado', 'EN_CONTENEDOR');
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $f['p3']])->assertJsonPath('data.resultado', 'OK');
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $f['p3']])->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $f['p4']])->assertJsonPath('data.resultado', 'SOBRANTE')
            ->assertJsonPath('data.control.esperado', 3)->assertJsonPath('data.control.leido', 2)->assertJsonPath('data.control.diferencia', 1)
            ->assertJsonPath('data.control.sobrantes', [$f['p4']])->assertJsonPath('data.control.pendientes', [$f['p5']]);
        $this->como($t)->postJson("{$r}/cerrar")->assertOk()->assertJsonPath('data.faltantes', 1)->assertJsonPath('data.estado', 'CON_DIFERENCIAS')
            ->assertJsonPath('data.control.faltantes', [$f['p5']]);
        $this->tenant->run(fn () => $this->assertEqualsCanonicalizing(['FALTANTE_MANIFIESTO', 'SOBRANTE'], Excepcion::pluck('tipo')->unique()->values()->all()));
        tenancy()->end();

        // Desconsolidar la saca en CBB: las piezas de LPZ quedan en el hub, la de CBB en el almacén destino.
        $this->como($t)->postJson("{$base}/contenedores/{$saca['id']}/desconsolidar")->assertOk()->assertJsonPath('data.piezas', 3);
        $this->tenant->run(function () use ($f) {
            $this->assertSame('ALD', Pieza::where('codigo', $f['p2'])->value('estado'));
            $this->assertSame(['HUB', null], [Pieza::where('codigo', $f['p1'][0])->value('estado'), Pieza::where('codigo', $f['p1'][0])->value('contenedor_id')]);
        });
        tenancy()->end();

        // Para transbordo en CBB: el manifiesto LPZ, con el próximo despacho sugerido.
        $tb = "{$base}/despachos/transbordo?sucursal_id={$f['cbb']}";
        $m = $this->como($t)->getJson($tb)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.destino', 'LPZ')
            ->assertJsonPath('data.0.piezas', 1)->assertJsonPath('data.0.sugerencia.proximo_destino', 'LPZ')
            ->assertJsonPath('data.0.sugerencia.salida', '2026-12-02 08:00')->json('data.0.id');
        $d2 = $this->como($t)->postJson("{$base}/despachos", ['sucursal_id' => $f['cbb'], 'transportista_id' => $f['transportista'], 'itinerario_id' => $f['cbbLpz'],
            'salida_en' => '2026-12-02 08:00'])->assertCreated()->json('data');
        $this->como($t)->getJson($tb)->assertJsonPath('data.0.sugerencia.despacho_abierto.numero', $d2['numero']);
        $this->como($t)->postJson("{$base}/despachos/{$d1['id']}/manifiestos", ['manifiesto_id' => $m])->assertUnprocessable();
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/manifiestos", ['manifiesto_id' => $m])->assertOk()
            ->assertJsonPath('data.manifiestos.0.transbordo', true);
        // Las piezas de la saca siguen sueltas a LPZ.
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/items", ['codigo' => $f['p1'][0]])->assertOk();
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/items", ['codigo' => $f['p1'][1]])->assertOk();
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/salida")->assertOk()->assertJsonPath('data.piezas', 3);
        $this->como($t)->getJson($tb)->assertJsonCount(0, 'data');

        // En LPZ: recibir todo; todas llegan a su ciudad destino.
        $this->como($t)->postJson("{$base}/recepciones/{$d2['numero']}/recibir-todo")->assertOk()
            ->assertJsonPath('data.manifiestos.0.estado', 'RECIBIDO')->assertJsonPath('data.manifiestos.1.estado', 'RECIBIDO');
        $this->tenant->run(function () use ($f) {
            $this->assertSame('ARR', Guia::find($f['g3'])->estado);
            $this->assertSame('ARR', Guia::find($f['g1'])->estado);
            $this->assertSame(0, GuiaTramo::where('guia_id', $f['g1'])->where('estado', '<>', 'COMPLETADO')->count());
            $this->assertSame(2, Despacho::count());
        });
        tenancy()->end();

        // Permisos: el cajero no despacha.
        $this->como($this->token('caja@log.test'))->getJson("{$base}/despachos?sucursal_id={$f['scz']}")->assertForbidden()
            ->assertJsonPath('permiso', 'despacho.gestionar');
    }
}
