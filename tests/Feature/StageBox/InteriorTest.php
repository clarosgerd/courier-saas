<?php

namespace Tests\Feature\StageBox;

use App\Actions\RecordGuiaEventoAction;
use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Box\Casilleros;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageBOX · BOX-05 envíos al interior y StageLOG · LOG-23: convenio de entrega, solicitud, aceptación y tracking encadenado. */
class InteriorTest extends StageAdminTestCase
{
    public function test_convenio_solicitud_aceptacion_y_rastreo_encadenado(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $ciudad = fn ($c) => Ciudad::where('codigo', $c)->value('id');

        // La courier que entrega en el interior: recibe en Santa Cruz y tiene tarifa SCZ → CBB.
        $this->empresa('cour-int-test');
        $cour = ['tenant' => $this->tenant, 'base' => $this->base];
        $this->tenant->update(['name' => 'BC Plus']);
        $this->usuario('desp@bcplus.test', 'despachador');
        $fc = $this->tenant->run(function () use ($ciudad) {
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'BC Plus Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            Branch::create(['abreviatura' => 'CBB', 'name' => 'BC Plus Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $ciudad('CBB'), 'address' => 'y', 'tipo' => 'OFICINA']);
            $s = Servicio::create(['codigo' => 'EST', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL']);
            $t = Tarifario::create(['nombre' => 'Nacional', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $ciudad('VVI'), 'ciudad_destino_id' => $ciudad('CBB'), 'importe_base' => 25]);

            return ['scz' => $scz->id, 'servicio' => $s->id];
        });
        tenancy()->end();

        // El casillero: dos paquetes de Ximena listos en Santa Cruz.
        $this->empresa('box-int-test');
        $box = ['tenant' => $this->tenant, 'base' => $this->base];
        $this->tenant->update(['name' => 'USA Box Bolivia']);
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $fb = $this->tenant->run(function () use ($ciudad) {
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $ciudad('MIA'), 'address' => 'Doral', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'UBB Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);
            $c = app(Casilleros::class)->abrir(Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ximena Paz', 'nro_documento' => '4455667',
                'celular' => '70011122', 'canal_alta' => 'ADMIN']), $scz->id);

            return ['wh' => $wh->id, 'casillero' => $c->codigo];
        });
        tenancy()->end();
        $tb = $this->token('box@ubb.test');
        $b = "{$this->base}/box";
        $paquete = fn ($tracking) => $this->como($tb)->post("{$b}/recepcion", ['sucursal_id' => $fb['wh'], 'tracking' => $tracking, 'casillero' => $fb['casillero'], 'peso_kg' => 2,
            'foto_paquete' => UploadedFile::fake()->image('p.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('e.jpg')], ['Accept' => 'application/json'])->assertCreated()->json('data');
        [$p1, $p2] = [$paquete('TRK-INT-1'), $paquete('TRK-INT-2')];
        // (Atajo del fixture: ya llegaron a Santa Cruz y están listos.)
        $this->tenant->run(fn () => BoxPaquete::whereIn('id', [$p1['id'], $p2['id']])->update(['estado' => 'LISTO']));
        tenancy()->end();

        // 1. El casillero pide convenio de entrega a la courier; sin aprobar, no se manda nada.
        $this->como($tb)->postJson("{$b}/interior/convenios", ['empresa' => 'cour-int-test'])->assertCreated()->assertJsonPath('data.estado', 'SOLICITADO');
        $solicitud = ['paquete_ids' => [$p1['id']], 'empresa_id' => 'cour-int-test', 'ciudad_destino' => 'CBB', 'direccion' => 'Calle Jordán 456', 'referencia' => 'Puerta azul'];
        $this->como($tb)->postJson("{$b}/interior", $solicitud)->assertUnprocessable()->assertJsonPath('errors.empresa_id.0', 'BC Plus no tiene aprobado el convenio de entrega con tu empresa.');

        // 2. La courier lo aprueba (LOG-23): cliente corporativo a crédito, servicio y ciudades.
        [$this->tenant, $this->base] = [$cour['tenant'], $cour['base']];
        $tc = $this->token('desp@bcplus.test');
        $log = "{$this->base}/log/convenios";
        $conv = $this->como($tc)->getJson("{$log}?estado=SOLICITADO")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.empresa', 'USA Box Bolivia')
            ->assertJsonPath('data.0.tipo', 'ENTREGA')->json('data.0.id');
        $this->como($tc)->postJson("{$log}/{$conv}/aprobar", ['limite_credito' => 3000, 'servicio_id' => $fc['servicio'], 'ciudades' => ['cbb', 'LPB']])->assertOk()
            ->assertJsonPath('data.estado', 'APROBADO')->assertJsonPath('data.ciudades', ['CBB', 'LPB']);

        // 3. El casillero manda la solicitud (ciudad fuera del convenio: no).
        [$this->tenant, $this->base] = [$box['tenant'], $box['base']];
        $tb = $this->token('box@ubb.test');
        $this->como($tb)->getJson("{$b}/interior/convenios")->assertOk()->assertJsonPath('data.0.estado', 'APROBADO')->assertJsonPath('data.0.servicio', 'Estándar');
        $this->como($tb)->postJson("{$b}/interior", ['ciudad_destino' => 'SRE'] + $solicitud)->assertUnprocessable()->assertJsonValidationErrors('ciudad_destino');
        // Sin pagar (QR) no se manda al interior: la courier no cobra lo del casillero.
        $this->como($tb)->postJson("{$b}/interior", $solicitud)->assertUnprocessable()
            ->assertJsonPath('errors.paquete_ids.0', "{$p1['codigo']} tiene Bs 417,60 por pagar: pagalo con QR antes de mandarlo al interior.");
        $this->tenant->run(function () use ($p1, $p2) {
            foreach ([$p1, $p2] as $p) {
                $g = Guia::find($p['guia_id']);
                Pago::create(['cliente_id' => $g->cliente_id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => 'QR', 'importe' => 417.6, 'estado' => 'CONFIRMADO', 'pagado_en' => now()]);
            }
        });
        tenancy()->end();
        $envio = $this->como($tb)->postJson("{$b}/interior", $solicitud)->assertCreated()->assertJsonPath('data.estado', 'SOLICITADO')
            ->assertJsonPath('data.destinatario.nombre', 'Ximena Paz')->assertJsonPath('data.paquetes', [$p1['codigo']])->json('data.id');
        $this->como($tb)->postJson("{$b}/interior", $solicitud)->assertUnprocessable()->assertJsonPath('errors.paquete_ids.0', "{$p1['codigo']} ya está en un envío al interior.");
        $rech = $this->como($tb)->postJson("{$b}/interior", ['paquete_ids' => [$p2['id']]] + $solicitud)->assertCreated()->json('data.id');

        // 4. La courier acepta una (crea su guía a crédito con el código del bulto) y rechaza la otra.
        [$this->tenant, $this->base] = [$cour['tenant'], $cour['base']];
        $tc = $this->token('desp@bcplus.test');
        $bandeja = $this->como($tc)->getJson("{$log}/envios")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.empresa', 'USA Box Bolivia')->json('data');
        $guiaCourier = $this->como($tc)->postJson("{$log}/envios/{$bandeja[0]['id']}/aceptar", ['sucursal_id' => $fc['scz']])->assertOk()
            ->assertJsonPath('data.estado', 'ACEPTADO')->json('data.guia');
        $this->como($tc)->postJson("{$log}/envios/{$bandeja[1]['id']}/rechazar", ['motivo' => 'Contenido no permitido'])->assertOk()->assertJsonPath('data.estado', 'RECHAZADO');
        $cour['tenant']->run(function () use ($guiaCourier, $p1) {
            $g = Guia::find($guiaCourier['id']);
            $this->assertSame(['CREDITO', 'USA Box Bolivia', 25.0], [$g->modalidad_pago, $g->cliente->nombre, (float) $g->importe_total]);
            $this->assertSame($p1['codigo'], Pieza::where('guia_id', $g->id)->value('codigo'));
            $this->assertSame('Calle Jordán 456 (Puerta azul)', $g->destinatario['direccion']);
        });
        tenancy()->end();

        // 5. En el casillero: aceptado (TRF "En camino a su ciudad") y el otro rechazado con motivo.
        [$this->tenant, $this->base] = [$box['tenant'], $box['base']];
        $tb = $this->token('box@ubb.test');
        $this->como($tb)->getJson("{$b}/interior/{$envio}")->assertOk()->assertJsonPath('data.estado', 'ACEPTADO')
            ->assertJsonPath('data.guia_courier', (string) $guiaCourier['numero'])->assertJsonPath('data.ultimo_estado_courier', 'TRF');
        $this->como($tb)->getJson("{$b}/interior?estado=RECHAZADO")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $rech)
            ->assertJsonPath('data.0.motivo_rechazo', 'Contenido no permitido');
        $box['tenant']->run(function () use ($p1) {
            $this->assertSame('TRF', Guia::find($p1['guia_id'])->estado);
            $this->assertSame('EN_CAMINO', BoxPaquete::find($p1['id'])->estado);
        });
        tenancy()->end();

        // 6. La courier entrega: el casillero lo ve entregado y el rastreo une a las dos empresas.
        $cour['tenant']->run(fn () => app(RecordGuiaEventoAction::class)->handle(Guia::find($guiaCourier['id']), ['estado' => 'ENT', 'note' => 'Entregado']));
        tenancy()->end();
        $box['tenant']->run(function () use ($p1) {
            $this->assertSame('ENT', Guia::find($p1['guia_id'])->estado);
            $this->assertSame('ENTREGADO', BoxPaquete::find($p1['id'])->estado);
            $this->assertSame('BC Plus: Entregado', DB::table('evento_tracking')->where('guia_id', $p1['guia_id'])->where('estado', 'ENT')->value('descripcion'));
        });
        tenancy()->end();
        $rastreo = collect($this->como($tb)->getJson("{$b}/interior/{$envio}")->assertJsonPath('data.ultimo_estado_courier', 'ENT')->json('data.rastreo'));
        $this->assertSame(['USA Box Bolivia', 'BC Plus'], $rastreo->pluck('empresa')->unique()->values()->all());
        $this->assertTrue($rastreo->contains(fn ($x) => $x['empresa'] === 'BC Plus' && $x['estado'] === 'ENT'));

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/interior")->assertForbidden()->assertJsonPath('permiso', 'box.interior');
    }
}
