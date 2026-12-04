<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Jobs\GenerateGuiaLabel;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Transportista;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * LOG-17 "Retener": la guía observada queda retenida en origen; no se consolida ni se despacha (la
 * API responde 422 y la base lo impide igual) hasta que se libera con motivo.
 */
class RetencionGuiaTest extends StageAdminTestCase
{
    public function test_retener_bloquea_y_liberar_desbloquea(): void
    {
        Bus::fake([SendWhatsAppPlantilla::class, GenerateGuiaLabel::class]);
        $this->travelTo(Carbon::parse('2026-12-04 14:00:00'));
        $this->empresa('test-log-retencion');
        $this->usuario('desp@ret.test', 'despachador');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr) => Branch::create(['abreviatura' => $abr, 'name' => $abr, 'city' => $abr, 'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x']);
            [$scz, $lpz] = [$b('VVI', 'SCZ'), $b('LPB', 'LPZ')];
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'sender_name' => 'Ana',
                'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111', 'recipient_address' => 'y',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'piezas' => [['peso_kg' => 1], ['peso_kg' => 2]]]);

            return ['scz' => $scz->id, 'lpz' => $lpz->id, 't' => $t->id, 'g' => $g->id, 'numero' => $g->numero,
                'p' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo')->all()];
        });
        tenancy()->end();
        $t = $this->token('desp@ret.test');
        $l = "{$this->base}/log";
        foreach ($f['p'] as $codigo) {
            $this->como($t)->postJson("{$l}/lecturas", ['sucursal_id' => $f['scz'], 'modo' => 'LLEGADA', 'codigo' => $codigo])->assertJsonPath('data.resultado', 'OK');
        }

        // Observada y retenida.
        $o = $this->como($t)->postJson("{$l}/observaciones", ['codigo' => $f['p'][0], 'tipo' => 'CONTENIDO_PROHIBIDO', 'detalle' => 'Parece un aerosol'])->assertCreated()->json('data.id');
        $this->como($t)->postJson("{$l}/observaciones/{$o}/resolver", ['resolucion' => 'RETENIDA', 'motivo' => 'Esperando la hoja de seguridad'])->assertOk()
            ->assertJsonPath('data.resolucion', 'RETENIDA');
        $this->como($t)->getJson("{$l}/observaciones/retenidas?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.guia.numero', $f['numero'])->assertJsonPath('data.0.motivo', 'Esperando la hoja de seguridad')->assertJsonPath('data.0.observacion_id', $o);
        $this->como($t)->getJson("{$l}/guias/{$f['numero']}")->assertOk()->assertJsonPath('data.cabecera.retencion.motivo', 'Esperando la hoja de seguridad')
            ->assertJsonPath('data.cabecera.chips', fn ($c) => in_array('RETENIDA', $c, true));

        // No se consolida ni se despacha.
        $saca = $this->como($t)->postJson("{$l}/contenedores", ['sucursal_id' => $f['scz'], 'sucursal_destino_id' => $f['lpz'], 'tipo' => 'SACA'])->json('data');
        $this->como($t)->postJson("{$l}/contenedores/{$saca['id']}/piezas", ['codigo' => $f['p'][0]])->assertUnprocessable()->assertJsonPath('codigo', 'GUIA_RETENIDA');
        $d = $this->como($t)->postJson("{$l}/despachos", ['sucursal_id' => $f['scz'], 'transportista_id' => $f['t'], 'sucursal_destino_id' => $f['lpz'],
            'salida_en' => '2026-12-04 18:00'])->assertCreated()->json('data');
        $this->como($t)->postJson("{$l}/despachos/{$d['id']}/items", ['codigo' => $f['p'][1]])->assertUnprocessable()->assertJsonPath('codigo', 'GUIA_RETENIDA');
        $this->como($t)->getJson("{$l}/despachos/{$d['id']}/automaticos")->assertOk()->assertJsonCount(0, 'data.destinos');
        // La base lo impide igual.
        $this->tenant->run(function () use ($f) {
            try {
                Guia::whereKey($f['g'])->update(['estado' => 'DES']);
                $this->fail('La base dejó mover una guía retenida.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('está retenida', $e->getMessage());
            }
        });
        tenancy()->end();

        // Liberar: vuelve a viajar.
        $this->como($t)->postJson("{$l}/observaciones/{$o}/liberar", ['motivo' => 'Trajo la hoja de seguridad'])->assertOk()->assertJsonPath('data.guia.retenida', false);
        $this->como($t)->postJson("{$l}/observaciones/{$o}/liberar", ['motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('guia');
        $this->como($t)->postJson("{$l}/contenedores/{$saca['id']}/piezas", ['codigo' => $f['p'][0]])->assertOk();
        $this->como($t)->getJson("{$l}/observaciones/retenidas")->assertOk()->assertJsonCount(0, 'data');

        // Con una pieza dentro de un contenedor no se puede retener.
        $o2 = $this->como($t)->postJson("{$l}/observaciones", ['codigo' => $f['p'][1], 'tipo' => 'OTRO', 'detalle' => 'Revisar'])->assertCreated()->json('data.id');
        $this->como($t)->postJson("{$l}/observaciones/{$o2}/resolver", ['resolucion' => 'RETENIDA', 'motivo' => 'x'])->assertUnprocessable()
            ->assertJsonPath('errors.resolucion.0', fn ($m) => str_contains($m, 'Sacá las piezas del contenedor'));
    }
}
