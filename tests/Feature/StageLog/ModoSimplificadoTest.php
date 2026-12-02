<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Almacen;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Despacho;
use App\Models\Excepcion;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Transportista;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Modo simplificado (sección 6.20, flujo V): Sucre registra y rotula a mano, arma los manifiestos
 * automáticos y cuenta los bultos; La Paz cuenta al llegar, verifica la muestra, guarda en estantes
 * por regla y, por las diferencias, queda en recepción física obligatoria.
 */
class ModoSimplificadoTest extends StageAdminTestCase
{
    public function test_rotulo_manifiestos_automaticos_conteo_muestra_escalamiento_y_estantes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-simplificado');
        $this->usuario('admin@log.test');
        $this->usuario('desp@log.test', 'despachador');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre, $modo) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x', 'modo_operacion' => $modo]);
            [$sre, $lpz, $cbb] = [$b('SRE', 'SRE', 'Sucre', 'SIMPLIFICADO'), $b('LPB', 'LPZ', 'La Paz', 'SIMPLIFICADO'), $b('CBB', 'CBB', 'Cochabamba', 'COMPLETO')];
            Almacen::create(['sucursal_id' => $lpz->id, 'nombre' => 'Central LPZ']);
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            // Tolera una diferencia en 30 días: con la segunda, recepción física obligatoria.
            ParametrosEmpresa::guardar(['simplificado' => ['max_diferencias_30d' => 1]]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = fn ($origen, $ciudadOrigen, $d) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id,
                'branch_id' => $origen->id, 'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => $ciudadOrigen, 'destination_city' => $d, 'piezas' => [['peso_kg' => 1]]]);
            $lpzGuias = collect(range(1, 5))->map(fn () => $guia($sre, 'Sucre', 'La Paz'));
            $manual = $guia($sre, 'Sucre', 'La Paz');
            Pieza::where('guia_id', $manual->id)->update(['etiqueta_estado' => 'MANUAL']);
            $aCbb = $guia($sre, 'Sucre', 'Cochabamba');
            $deCbb = $guia($cbb, 'Cochabamba', 'La Paz');

            return ['sre' => $sre->id, 'lpz' => $lpz->id, 't' => $t->id, 'guias' => $lpzGuias->pluck('numero')->all(),
                'manual' => Pieza::where('guia_id', $manual->id)->value('codigo'), 'aCbb' => $aCbb->numero, 'deCbb' => $deCbb->numero,
                'g1' => $lpzGuias[0]->id, 'dv1' => $lpzGuias[0]->digito_verif];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $base = "{$this->base}/log";

        // Rótulo: lo que se escribe en el sobre (solo en sucursales simplificadas).
        $n1 = $f['guias'][0];
        $this->como($t)->postJson("{$base}/guias/{$n1}/rotulos")->assertOk()
            ->assertJsonPath('data.rotulos.0.rotulo', "LPZ {$n1}-{$f['dv1']} · 1/1");
        $this->como($t)->postJson("{$base}/guias/{$f['deCbb']}/rotulos")->assertUnprocessable()->assertJsonValidationErrors('guia');
        $this->tenant->run(fn () => $this->assertSame('ROTULO', Pieza::where('guia_id', $f['g1'])->value('etiqueta_estado')));
        tenancy()->end();

        // Despacho SRE → LPZ con manifiestos automáticos: la pieza con número a mano queda fuera.
        $d = $this->como($t)->postJson("{$base}/despachos", ['sucursal_id' => $f['sre'], 'transportista_id' => $f['t'], 'sucursal_destino_id' => $f['lpz'],
            'salida_en' => '2026-12-01 18:00'])->assertCreated()->assertJsonPath('data.origen_simplificada', true)->json('data');
        $this->como($t)->getJson("{$base}/despachos/{$d['id']}/automaticos")->assertOk()
            ->assertJsonCount(1, 'data.destinos')->assertJsonPath('data.destinos.0.destino', 'LPZ')->assertJsonPath('data.destinos.0.guias', 5)
            ->assertJsonPath('data.con_numero_a_mano.0.pieza', $f['manual'])
            ->assertJsonPath('data.con_numero_a_mano.0.aviso', 'Pega su sticker antes de despacharla');
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/automaticos")->assertOk()
            ->assertJsonPath('data.armado.piezas', 5)->assertJsonPath('data.despacho.manifiestos.0.total_piezas', 5)
            ->assertJsonPath('data.despacho.bultos.esperado', 5);
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/automaticos")->assertUnprocessable();

        // Sin el conteo ("Entrego 5 bultos") no sale.
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/salida")->assertUnprocessable()->assertJsonPath('codigo', 'FALTA_CONTEO');
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/conteo", ['contado' => 5])->assertOk()->assertJsonPath('data.diferencia', 0);
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/conteo", ['contado' => 5])->assertUnprocessable();
        $this->como($t)->postJson("{$base}/despachos/{$d['id']}/salida")->assertOk()->assertJsonPath('data.estado', 'EN_TRANSITO');

        // LPZ: "Recibo 4 bultos" (diferencia registrada), luego "Recibir todo" con muestra.
        $r = "{$base}/recepciones/{$d['numero']}";
        $this->como($t)->postJson("{$r}/recibir-todo")->assertUnprocessable()->assertJsonPath('codigo', 'FALTA_CONTEO');
        $this->como($t)->postJson("{$r}/conteo", ['contado' => 4])->assertOk()->assertJsonPath('data.esperado', 5)
            ->assertJsonPath('data.diferencia', -1)->assertJsonPath('data.recepcion_fisica_hasta', null);
        $rec = $this->como($t)->postJson("{$r}/recibir-todo", ['modo' => 'TEORICA'])->assertOk()
            ->assertJsonPath('data.recepcion_modo', 'ALEATORIA')->assertJsonCount(3, 'data.muestra')->assertJsonPath('data.bultos.llegada.diferencia', -1)->json('data');
        $this->como($t)->postJson("{$r}/muestra/verificar", ['digitos' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('digitos');
        $this->como($t)->postJson("{$r}/muestra/verificar", ['digitos' => (string) $f['aCbb']])->assertUnprocessable();
        foreach (array_slice($rec['muestra'], 0, 2) as $m) {
            $this->como($t)->postJson("{$r}/muestra/verificar", ['digitos' => (string) $m['guia']])->assertOk()->assertJsonPath('data.pieza', $m['pieza']);
        }
        // Falta una de la muestra: recibir en forma física, y LPZ supera el máximo de diferencias.
        $this->como($t)->postJson("{$r}/muestra/cerrar")->assertOk()->assertJsonPath('data.resultado', 'PASAR_A_FISICA')
            ->assertJsonPath('data.estado', 'CON_DIFERENCIAS')->assertJsonPath('data.destino_recepcion_fisica_hasta', '2026-12-31');
        $this->como($t)->postJson("{$r}/muestra/cerrar")->assertUnprocessable();
        $this->tenant->run(fn () => $this->assertEqualsCanonicalizing(['CONTEO_DIFERENCIA', 'MUESTRA_FALLIDA'], Excepcion::pluck('tipo')->all()));
        tenancy()->end();

        // "Guardar en estantes": origen + último dígito de la guía (SRE-n), sin escanear.
        $estantes = $this->como($t)->postJson("{$r}/estantes")->assertOk()->assertJsonCount(5, 'data')->json('data');
        foreach ($estantes as $e) {
            $this->assertSame('SRE-'.substr((string) $e['guia'], -1), $e['estante']);
        }
        $this->tenant->run(function () use ($f) {
            $p = Pieza::with('ubicacion')->where('guia_id', $f['g1'])->first();
            $this->assertSame('SRE-'.substr((string) Guia::find($f['g1'])->numero, -1), $p->ubicacion->codigo);
            $this->assertSame('ALD', $p->estado);
        });
        tenancy()->end();

        // ADM-03: estado de control de La Paz.
        $a = $this->token('admin@log.test');
        $this->como($a)->getJson("{$this->base}/admin/sucursales/{$f['lpz']}")->assertOk()
            ->assertJsonPath('data.control.diferencias_30d', 2)->assertJsonPath('data.control.recepcion_fisica_obligatoria', true)
            ->assertJsonPath('data.control.banner', 'Recepción física obligatoria hasta el 31/12/2026 (2 diferencias en 30 días)')
            ->assertJsonCount(5, 'data.control.controles_minimos');

        // Próximo despacho a LPZ: ni teórica ni por muestra; solo física.
        $this->tenant->run(fn () => Pieza::where('codigo', $f['manual'])->update(['etiqueta_estado' => 'IMPRESA']));
        tenancy()->end();
        $d2 = $this->como($t)->postJson("{$base}/despachos", ['sucursal_id' => $f['sre'], 'transportista_id' => $f['t'], 'sucursal_destino_id' => $f['lpz'],
            'salida_en' => '2026-12-01 19:00'])->assertCreated()->json('data');
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/automaticos")->assertOk()->assertJsonPath('data.armado.piezas', 1);
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/conteo", ['contado' => 1])->assertOk();
        $this->como($t)->postJson("{$base}/despachos/{$d2['id']}/salida")->assertOk();
        $r2 = "{$base}/recepciones/{$d2['numero']}";
        $this->como($t)->postJson("{$r2}/conteo", ['contado' => 1])->assertOk()->assertJsonPath('data.diferencia', 0);
        $this->como($t)->postJson("{$r2}/recibir-todo", ['modo' => 'ALEATORIA'])->assertUnprocessable()
            ->assertJsonPath('codigo', 'RECEPCION_FISICA_OBLIGATORIA')
            ->assertJsonPath('message', 'Por diferencias recientes, esta sucursal debe recibir uno a uno hasta el 31/12/2026.');
        $this->como($t)->postJson("{$r2}/recibir-todo", ['modo' => 'FISICA'])->assertOk()->assertJsonPath('data.recepcion_modo', 'FISICA')
            ->assertJsonPath('data.muestra', []);
        $this->tenant->run(fn () => $this->assertSame('FISICA', Despacho::where('numero', $d2['numero'])->value('recepcion_modo')));
    }
}
