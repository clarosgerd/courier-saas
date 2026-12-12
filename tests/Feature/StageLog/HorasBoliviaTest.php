<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Pieza;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * StageLOG devuelve los instantes en hora de Bolivia (convención: texto sin zona = La Paz). A las
 * 22:30 del 11/12 en La Paz son las 02:30 UTC del 12: antes salía "2026-12-12 02:30".
 */
class HorasBoliviaTest extends StageAdminTestCase
{
    public function test_la_guia_interna_muestra_las_horas_en_bolivia(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 02:30:00', 'UTC'));
        $this->empresa('test-log-horas');
        $this->usuario('desp@log-horas.test', 'despachador');
        $f = $this->tenant->run(function () {
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz',
                'ciudad_id' => Ciudad::where('codigo', 'VVI')->value('id'), 'address' => 'x']);
            $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Roberto', 'recipient_phone' => '71234567',
                'recipient_address' => 'Av. Arce 100', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => [['peso_kg' => 2]]]);

            return ['scz' => $scz->id, 'numero' => $g->numero, 'id' => $g->id, 'pieza' => Pieza::where('guia_id', $g->id)->value('codigo')];
        });
        tenancy()->end();
        $t = $this->token('desp@log-horas.test');
        $this->como($t)->postJson("{$this->base}/log/lecturas", ['sucursal_id' => $f['scz'], 'modo' => 'LLEGADA', 'codigo' => $f['pieza']])->assertOk();

        $this->como($t)->getJson("{$this->base}/log/guias/buscar?q={$f['numero']}")->assertOk()
            ->assertJsonPath('data.guias.0.creada_en', '2026-12-11 22:30');
        $detalle = $this->como($t)->getJson("{$this->base}/log/guias/{$f['id']}")->assertOk()->json('data');
        $this->assertSame('2026-12-11 22:30', $detalle['tracking'][0]['ocurrido_en'] ?? null);
    }
}
