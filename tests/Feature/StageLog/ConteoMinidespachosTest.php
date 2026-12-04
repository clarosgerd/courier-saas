<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Excepcion;
use App\Models\Pieza;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Conteo de bultos en los minidespachos (modo simplificado): la oficina cuenta al entregar el reparto
 * (LOG-18) y al recibir la recolección en la playa (LOG-19). En una sucursal simplificada, "Recibir
 * todo" exige el conteo; las diferencias son excepciones y llevan a la recepción física obligatoria.
 */
class ConteoMinidespachosTest extends StageAdminTestCase
{
    public function test_conteo_al_entregar_y_al_recibir_minidespachos(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 14:00:00'));
        $this->empresa('test-log-conteo-md');
        $this->usuario('desp@conteo.test', 'despachador');
        $moto = $this->usuario('moto@conteo.test', 'mensajero');
        $f = $this->tenant->run(function () use ($moto) {
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $s = Branch::create(['abreviatura' => 'SRE', 'name' => 'Sucre', 'city' => 'Sucre', 'ciudad_id' => Ciudad::where('codigo', 'SRE')->value('id'),
                'address' => 'x', 'modo_operacion' => 'SIMPLIFICADO']);
            Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'y']);
            ParametrosEmpresa::guardar(['simplificado' => ['max_diferencias_30d' => 1]]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $piezas = collect(range(1, 3))->map(fn () => Pieza::where('guia_id', app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id,
                'branch_id' => $s->id, 'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Sucre', 'destination_city' => 'La Paz',
                'piezas' => [['peso_kg' => 1]]])->id)->value('id'));
            $md = fn (string $tipo, string $estado) => DB::table('minidespacho')->insertGetId(['tipo' => $tipo, 'sucursal_id' => $s->id, 'user_id' => $moto,
                'fecha' => '2026-12-03', 'estado' => $estado]);
            $reparto = $md('REPARTO', 'LISTO');
            $recoleccion = $md('RECOLECCION', 'LISTO');
            $otra = $md('RECOLECCION', 'LISTO');
            foreach ([$reparto, $recoleccion] as $id) {
                DB::table('minidespacho_item')->insert($piezas->map(fn ($p) => ['minidespacho_id' => $id, 'pieza_id' => $p])->all());
            }
            DB::table('minidespacho_item')->insert(['minidespacho_id' => $otra, 'pieza_id' => $piezas[0]]);

            return ['sre' => $s->id, 'reparto' => $reparto, 'recoleccion' => $recoleccion, 'otra' => $otra];
        });
        tenancy()->end();
        $t = $this->token('desp@conteo.test');
        $l = "{$this->base}/log";

        // LOG-18: "Entrego 3 bultos" al mensajero.
        $this->como($t)->postJson("{$l}/minidespachos/{$f['reparto']}/conteo", ['contado' => 3])->assertOk()
            ->assertJsonPath('data.esperado', 3)->assertJsonPath('data.diferencia', 0);
        $this->como($t)->postJson("{$l}/minidespachos/{$f['reparto']}/conteo", ['contado' => 3])->assertUnprocessable();
        $this->como($t)->getJson("{$l}/minidespachos/{$f['reparto']}")->assertOk()->assertJsonPath('data.bultos.salida.contado', 3)
            ->assertJsonPath('data.bultos.conteo_obligatorio', true);

        // LOG-19 en una sucursal simplificada: sin contar no se recibe todo; "Recibo 2 bultos" deja la diferencia.
        $r = "{$l}/descargas/{$f['recoleccion']}";
        $this->como($t)->postJson("{$r}/recibir-todo")->assertUnprocessable()->assertJsonPath('codigo', 'FALTA_CONTEO');
        $this->como($t)->postJson("{$r}/conteo", ['contado' => 2])->assertOk()->assertJsonPath('data.diferencia', -1)
            ->assertJsonPath('data.recepcion_fisica_hasta', null);
        $this->como($t)->postJson("{$r}/recibir-todo")->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')
            ->assertJsonPath('data.bultos.llegada.diferencia', -1);
        $this->como($t)->postJson("{$r}/conteo", ['contado' => 3])->assertUnprocessable();

        // Segunda diferencia en 30 días: recepción física obligatoria; la teórica queda bloqueada.
        $o = "{$l}/descargas/{$f['otra']}";
        $this->como($t)->postJson("{$o}/conteo", ['contado' => 0])->assertOk()->assertJsonPath('data.recepcion_fisica_hasta', '2027-01-02');
        $this->como($t)->postJson("{$o}/recibir-todo")->assertUnprocessable()->assertJsonPath('codigo', 'RECEPCION_FISICA_OBLIGATORIA');
        $this->tenant->run(fn () => $this->assertSame(2, Excepcion::where('tipo', 'CONTEO_DIFERENCIA')->where('sucursal_id', $f['sre'])->count()));
    }
}
