<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Actions\RegistrarCambioEntregaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\Itinerario;
use App\Models\Pieza;
use App\Models\Transportista;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-12 Búsqueda y detalle interno de guía, LOG-13 Cambios del destinatario. */
class GuiasTest extends StageAdminTestCase
{
    public function test_busqueda_detalle_acciones_y_cambios_del_destinatario(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-guias');
        $this->usuario('admin@log.test');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('oper@log.test', 'operador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x']);
            [$scz, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('LPB', 'LPZ', 'La Paz')];
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            Itinerario::create(['transportista_id' => $t->id, 'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $lpz->id, 'dias_semana' => [1, 2, 3, 4, 5, 6, 7],
                'hora_salida' => '20:00', 'hora_corte' => '18:00', 'minutos_transito' => 900, 'vigente_desde' => '2026-01-01']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Comercial Ana', 'canal_alta' => 'ADMIN', 'nro_documento' => '4455667']);
            $guia = fn ($d, $nombre, $tel, $extra = []) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => $tel,
                'recipient_doc' => '5544332', 'recipient_address' => 'Av. Arce 100', 'origin_city' => 'Santa Cruz', 'destination_city' => $d,
                'piezas' => [['peso_kg' => 2], ['peso_kg' => 1]]] + $extra);
            $g1 = $guia('La Paz', 'Roberto Quispe', '71234567', ['payment_type' => 'cod', 'cod_amount' => 150]);
            $g2 = $guia('Santa Cruz', 'Carla Rojas', '76543210');
            $nueva = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $scz->ciudad_id, 'calle' => 'Calle Nueva', 'numero' => '45', 'punto' => [-63.17, -17.77]]);

            return ['scz' => $scz->id, 'lpz' => $lpz->id, 'g1' => $g1->numero, 'g1id' => $g1->id, 'g2' => $g2->numero, 'g2id' => $g2->id, 'dir' => $nueva->id,
                'p1' => Pieza::where('guia_id', $g1->id)->orderBy('nro_pieza')->pluck('codigo')->all()];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $b = "{$this->base}/log/guias";
        $this->como($t)->postJson("{$this->base}/log/lecturas", ['sucursal_id' => $f['scz'], 'modo' => 'LLEGADA', 'codigo' => $f['p1'][0]])->assertOk();

        // Búsqueda única.
        $this->como($t)->getJson("{$b}/buscar?q={$f['g1']}")->assertOk()->assertJsonPath('data.tipo', 'GUIA')->assertJsonPath('data.guias.0.numero', $f['g1']);
        $this->como($t)->getJson("{$b}/buscar?q=".urlencode($f['p1'][1]))->assertJsonPath('data.tipo', 'PIEZA')->assertJsonPath('data.guias.0.numero', $f['g1']);
        $this->como($t)->getJson("{$b}/buscar?q=71234567")->assertJsonPath('data.tipo', 'CONTACTO')->assertJsonCount(1, 'data.guias');
        $this->como($t)->getJson("{$b}/buscar?q=4455667")->assertJsonPath('data.tipo', 'CONTACTO')->assertJsonCount(2, 'data.guias');
        $this->como($t)->getJson("{$b}/buscar?q=rober")->assertJsonPath('data.tipo', 'NOMBRE')->assertJsonPath('data.guias.0.destinatario', 'Roberto Quispe');
        $this->como($t)->getJson("{$b}/buscar?q=zz")->assertJsonPath('data.tipo', 'NADA');

        // Detalle interno.
        $this->como($t)->getJson("{$b}/{$f['g1']}")->assertOk()
            ->assertJsonPath('data.cabecera.numero', $f['g1'])->assertJsonPath('data.cabecera.chips', ['COD'])
            ->assertJsonPath('data.resumen.destinatario.documento', '5544332')->assertJsonPath('data.resumen.codigo_ruteo', 'LPB')
            ->assertJsonPath('data.resumen.totales.cod', 150)->assertJsonPath('data.resumen.remitente.cliente.documento', '4455667')
            ->assertJsonCount(2, 'data.piezas')->assertJsonPath('data.piezas.0.estado', 'ALO')->assertJsonPath('data.piezas.0.lecturas.0.tipo', 'LLEGADA')
            ->assertJsonPath('data.ruta.tramos.0.desde', 'SCZ')->assertJsonPath('data.ruta.tramos.0.hasta', 'LPZ')
            ->assertJsonPath('data.seguro', null)->assertJsonPath('data.tracking.0.estado', 'REC');

        // Evento manual con motivo (una pieza) y anularlo: la pieza vuelve a su estado anterior.
        $p2 = $this->tenant->run(fn () => Pieza::where('codigo', $f['p1'][1])->value('id'));
        tenancy()->end();
        $this->como($t)->postJson("{$b}/{$f['g1']}/eventos", ['estado' => 'ENT', 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $ev = $this->como($t)->postJson("{$b}/{$f['g1']}/eventos", ['estado' => 'ALO', 'motivo' => 'Se recibió sin lectura', 'pieza_id' => $p2, 'sucursal_id' => $f['scz']])
            ->assertCreated()->assertJsonPath('data.piezas.1.estado', 'ALO')->assertJsonPath('data.cabecera.estado', 'ALO')
            ->json('data.tracking');
        $ultimo = collect($ev)->last();
        $this->assertSame(['ALO', 'Se recibió sin lectura', 'SCZ'], [$ultimo['estado'], $ultimo['nota_interna'], $ultimo['sucursal']]);
        $this->como($t)->postJson("{$b}/{$f['g1']}/eventos/{$ultimo['id']}/anular", ['motivo' => 'Cargado por error'])->assertOk()
            ->assertJsonPath('data.piezas.1.estado', 'REC')->assertJsonPath('data.cabecera.estado', 'ALO')
            ->assertJsonPath('data.tracking', fn ($tr) => collect($tr)->firstWhere('id', $ultimo['id'])['anulado']['por'] === 'Desp');
        $this->como($t)->postJson("{$b}/{$f['g1']}/eventos/{$ultimo['id']}/anular", ['motivo' => 'otra vez'])->assertUnprocessable();
        $this->como($t)->getJson("{$b}/{$f['g1']}?solo_publicos=1")->assertOk()
            ->assertJsonPath('data.tracking', fn ($tr) => collect($tr)->every(fn ($e) => $e['publico']));

        // Anular la guía: el despachador no tiene el permiso; el admin sí.
        $this->como($t)->postJson("{$b}/{$f['g2']}/anular", ['motivo' => 'Duplicada'])->assertForbidden()->assertJsonPath('permiso', 'guia.anular');

        // LOG-13: un retiro en sucursal aplicado por el call center se lleva a la guía (destino y plan de tramos).
        $this->tenant->run(function () use ($f) {
            $c = app(RegistrarCambioEntregaAction::class)->handle(Guia::find($f['g2id']), ['tipo' => 'RETIRO_SUCURSAL', 'sucursal_retiro_id' => $f['lpz']], 'CALLCENTER');
            $this->assertSame('APLICADA', $c->estado);
            $g = Guia::find($f['g2id']);
            $this->assertSame([$f['lpz'], $f['lpz']], [$g->sucursal_retiro_id, $g->sucursal_destino_id]);
            $this->assertSame(1, GuiaTramo::where('guia_id', $g->id)->count());
            // Dos cambios de dirección pendientes de aprobación.
            foreach ([1, 2] as $i) {
                DB::table('solicitud_cambio_entrega')->insert(['guia_id' => $f['g1id'], 'tipo' => 'DIRECCION', 'canal' => 'CALLCENTER', 'nueva_direccion_id' => $f['dir'],
                    'verificado_otp' => true, 'estado' => 'PENDIENTE_APROBACION']);
            }
        });
        tenancy()->end();
        $tOper = $this->token('oper@log.test');
        $c = "{$this->base}/log/cambios";
        $pend = $this->como($tOper)->getJson($c)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.guia', $f['g1'])->assertJsonPath('data.0.despues.direccion', 'Calle Nueva 45')
            ->assertJsonPath('data.0.nueva_direccion.lat', -17.77)->json('data');
        $this->como($tOper)->getJson("{$c}?estado=APLICADA")->assertJsonCount(1, 'data')->assertJsonPath('data.0.tipo', 'RETIRO_SUCURSAL')
            ->assertJsonPath('data.0.antes.sucursal_destino', 'SCZ')->assertJsonPath('data.0.despues.sucursal_retiro', 'LPZ');
        $this->como($tOper)->postJson("{$c}/{$pend[0]['id']}/aprobar")->assertOk()->assertJsonPath('data.estado', 'APLICADA')
            ->assertJsonPath('data.antes.direccion', 'Av. Arce 100');
        $this->como($tOper)->postJson("{$c}/{$pend[1]['id']}/rechazar")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($tOper)->postJson("{$c}/{$pend[1]['id']}/rechazar", ['motivo' => 'El remitente no lo autoriza'])->assertOk()
            ->assertJsonPath('data.estado', 'RECHAZADA')->assertJsonPath('data.motivo_rechazo', 'El remitente no lo autoriza');
        $this->como($tOper)->postJson("{$c}/{$pend[0]['id']}/aprobar")->assertUnprocessable();
        $this->tenant->run(fn () => $this->assertSame($f['dir'], Guia::find($f['g1id'])->direccion_entrega_id));
        tenancy()->end();
        $this->como($tOper)->getJson("{$b}/{$f['g1']}")->assertJsonPath('data.cabecera.chips', ['COD', 'CAMBIO DEL DESTINATARIO'])->assertJsonCount(2, 'data.cambios');

        $tAdmin = $this->token('admin@log.test');
        $this->como($tAdmin)->postJson("{$b}/{$f['g2']}/anular", ['motivo' => 'Duplicada'])->assertOk()
            ->assertJsonPath('data.cabecera.estado', 'ANU')->assertJsonPath('data.resumen.anulada_motivo', 'Duplicada');
        $this->como($tAdmin)->postJson("{$b}/{$f['g2']}/anular", ['motivo' => 'Duplicada'])->assertUnprocessable();

        // Permisos.
        $this->como($this->token('caja@log.test'))->getJson($c)->assertForbidden()->assertJsonPath('permiso', 'cambio_destinatario.gestionar');
    }
}
