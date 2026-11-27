<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\GuiaTramo;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-11 Red de hubs y tramos. */
class RedTest extends StageAdminTestCase
{
    public function test_tramos_simulador_plan_de_la_guia_y_replanificacion(): void
    {
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-red');
        $desp = $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        [$scz, $cbb, $lpz] = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre, $hub = false) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x', 'es_hub_transito' => $hub])->id;

            return [$b('VVI', 'SCZ', 'Santa Cruz'), $b('CBB', 'CBB', 'Cochabamba', true), $b('LPB', 'LPZ', 'La Paz')];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $u = "{$this->base}/log/red";

        // Transportistas.
        $bus = $this->como($t)->postJson("{$u}/transportistas", ['nombre' => 'Trans Copacabana', 'abreviatura' => 'tco', 'tipo_transporte' => 'BUS'])
            ->assertCreated()->assertJsonPath('data.abreviatura', 'TCO')->json('data.id');
        $this->como($t)->postJson("{$u}/transportistas", ['nombre' => 'Otro', 'abreviatura' => 'Tco', 'tipo_transporte' => 'BUS'])
            ->assertUnprocessable()->assertJsonValidationErrors('abreviatura');
        $this->como($t)->getJson("{$u}/transportistas")->assertOk()->assertJsonPath('data.transportistas.0.nombre', 'Trans Copacabana')
            ->assertJsonPath('data.tipos.0.codigo', 'AVION');

        // Tramos: SCZ → HUB CBB (todos los días) y CBB → LPZ (miércoles y viernes); el directo es más lento.
        $tramo = fn (array $d) => $this->como($t)->postJson("{$u}/tramos", ['transportista_id' => $bus] + $d);
        $tramo(['sucursal_origen_id' => $scz, 'sucursal_destino_id' => $scz, 'dias_semana' => [1], 'hora_salida' => '18:00', 'hora_corte' => '16:00', 'minutos_transito' => 60])
            ->assertUnprocessable()->assertJsonValidationErrors('sucursal_destino_id');
        $tramo(['sucursal_origen_id' => $scz, 'sucursal_destino_id' => $cbb, 'dias_semana' => [1], 'hora_salida' => '18:00', 'hora_corte' => '19:00', 'minutos_transito' => 60])
            ->assertUnprocessable()->assertJsonValidationErrors('hora_corte');
        $sczCbb = $tramo(['sucursal_origen_id' => $scz, 'sucursal_destino_id' => $cbb, 'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => '18:00',
            'hora_corte' => '16:30', 'minutos_transito' => 480, 'costo' => 350])->assertCreated()->assertJsonPath('data.costo', 350)->json('data.id');
        $cbbLpz = $tramo(['sucursal_origen_id' => $cbb, 'sucursal_destino_id' => $lpz, 'dias_semana' => [3, 5], 'hora_salida' => '08:00',
            'hora_corte' => '07:00', 'minutos_transito' => 420])->assertCreated()->json('data.id');
        $tramo(['sucursal_origen_id' => $scz, 'sucursal_destino_id' => $lpz, 'dias_semana' => [2], 'hora_salida' => '20:00',
            'hora_corte' => '19:00', 'minutos_transito' => 1200])->assertCreated();

        // Simulador: sale hoy 18:00, llega al hub 02:00, sale el miércoles 08:00 y llega 15:00 (29 h).
        $this->como($t)->getJson("{$u}/simular?origen_id={$scz}&destino_id={$lpz}")->assertOk()
            ->assertJsonPath('data.camino', 'SCZ → HUB CBB → LPZ')->assertJsonPath('data.minutos_total', 1740)
            ->assertJsonPath('data.tramos.0.eta_salida', '2026-12-01 18:00')->assertJsonPath('data.tramos.0.corte', '2026-12-01 16:30')
            ->assertJsonPath('data.tramos.1.eta_salida', '2026-12-02 08:00')->assertJsonPath('data.tramos.1.eta_llegada', '2026-12-02 15:00')
            ->assertJsonPath('data.fecha_estimada', '2026-12-02')->assertJsonPath('data.codigo_ruteo', 'LPB · CBB');
        $this->como($t)->getJson("{$u}/simular?origen_id={$lpz}&destino_id={$scz}")->assertOk()
            ->assertJsonPath('data.sin_camino', true)->assertJsonPath('data.camino', null);

        // Una guía nueva a La Paz: va a la sucursal LPZ, con su plan de tramos y código de ruteo.
        $guia = $this->tenant->run(function () use ($scz, $lpz) {
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
                'piezas' => [['peso_kg' => 1]]]);
            $this->assertSame($lpz, $g->sucursal_destino_id);
            $this->assertSame('LPB · CBB', $g->codigo_ruteo);
            $this->assertSame('2026-12-02', $g->fecha_estimada->toDateString());
            $tramos = GuiaTramo::where('guia_id', $g->id)->orderBy('orden')->get();
            $this->assertCount(2, $tramos);
            $this->assertSame('2026-12-02 15:00', substr((string) $tramos[1]->getRawOriginal('eta_llegada'), 0, 16));
            // Misma ciudad: sin tramos.
            $local = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Carla',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                'piezas' => [['peso_kg' => 1]]]);
            $this->assertSame($scz, $local->sucursal_destino_id);
            $this->assertSame(0, GuiaTramo::where('guia_id', $local->id)->count());

            return $g->id;
        });
        tenancy()->end();

        // Tabla de tramos: cuántas guías en curso usa cada uno.
        $this->como($t)->getJson("{$u}/tramos?origen_id={$scz}")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $sczCbb)->assertJsonPath('data.0.guias_activas', 1)->assertJsonPath('data.0.dias_semana', [1, 2, 3, 4, 5, 6, 7]);
        $this->como($t)->patchJson("{$u}/tramos/{$sczCbb}", ['hora_corte' => '18:30'])->assertUnprocessable()->assertJsonValidationErrors('hora_corte');
        $this->como($t)->patchJson("{$u}/tramos/{$sczCbb}", ['hora_corte' => '17:00', 'costo' => 400])->assertOk()
            ->assertJsonPath('data.corte', '17:00')->assertJsonPath('data.costo', 400);

        // No se desactiva el transportista con tramos activos.
        $this->como($t)->patchJson("{$u}/transportistas/{$bus}", ['activo' => false])->assertUnprocessable()->assertJsonValidationErrors('activo');

        // Desactivar CBB → LPZ: la guía se replanifica por el directo (sale hoy 20:00, llega mañana 16:00).
        $this->como($t)->postJson("{$u}/tramos/{$cbbLpz}/desactivar")->assertOk()
            ->assertJsonPath('data.tramo.activo', false)->assertJsonPath('data.guias_activas', 1)
            ->assertJsonPath('data.replanificadas', 1)->assertJsonPath('data.sin_camino', []);
        $this->tenant->run(function () use ($guia) {
            $this->assertSame(['REPLANIFICADO', 'REPLANIFICADO', 'PLANIFICADO'], GuiaTramo::where('guia_id', $guia)->orderBy('orden')->pluck('estado')->all());
            $nuevo = GuiaTramo::where('guia_id', $guia)->where('estado', 'PLANIFICADO')->first();
            $this->assertSame('2026-12-02 16:00', substr((string) $nuevo->getRawOriginal('eta_llegada'), 0, 16));
            $this->assertSame('LPB', Guia::find($guia)->codigo_ruteo);
        });
        tenancy()->end();
        $this->como($t)->postJson("{$u}/tramos/{$cbbLpz}/desactivar")->assertUnprocessable();

        // Mapa: nodos y tramos activos con su frecuencia semanal.
        $this->como($t)->getJson($u)->assertOk()->assertJsonCount(3, 'data.nodos')->assertJsonPath('data.nodos.0.es_hub', true)
            ->assertJsonCount(2, 'data.tramos')->assertJsonPath('data.tramos.0.salidas_semana', 7)->assertJsonPath('data.tramos.0.transportistas', 'Trans Copacabana');

        // Permisos: el cajero no configura la red.
        $this->como($this->token('caja@log.test'))->getJson($u)->assertForbidden()->assertJsonPath('permiso', 'red.configurar');
    }
}
