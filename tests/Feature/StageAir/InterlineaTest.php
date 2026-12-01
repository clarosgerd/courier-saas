<?php

namespace Tests\Feature\StageAir;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Itinerario;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Transportista;
use App\Models\Vuelo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** Interlínea: un courier despacha sus sacas a una aerolínea de la plataforma y el tracking se encadena. */
class InterlineaTest extends StageAdminTestCase
{
    public function test_convenio_awb_automatica_vuelo_y_entrega_al_courier(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));

        // La aerolínea: aeropuertos, servicio aéreo con tarifa y un vuelo.
        $this->empresa('aero-il-test');
        $aero = ['tenant' => $this->tenant, 'base' => $this->base];
        $this->tenant->update(['name' => 'Aerolínea Andina']);
        $this->usuario('agente@aero.test', 'agente_aereo');
        $fa = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $a = fn ($c, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $c->nombre, 'ciudad_id' => $c->id, 'address' => 'Aeropuerto', 'tipo' => 'AEROPUERTO']);
            [$viru, $alto] = [$a($vvi, 'VVI', 'Aeropuerto Viru Viru'), $a($lpb, 'LPB', 'Aeropuerto El Alto')];
            $s = Servicio::create(['codigo' => 'AER', 'nombre' => 'Aéreo', 'ambito' => 'AEREO']);
            $t = Tarifario::create(['nombre' => 'Aéreo', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'importe_base' => 100]);
            $vuelo = Vuelo::create(['numero_vuelo' => 'BX501', 'fecha' => '2026-12-01', 'origen_id' => $viru->id, 'destino_id' => $alto->id,
                'salida_prog' => '2026-12-02 00:00:00', 'llegada_prog' => '2026-12-02 01:05:00', 'capacidad_kg' => 1000, 'cierre_carga' => '2026-12-01 22:00:00']);

            return ['viru' => $viru->id, 'alto' => $alto->id, 'servicio' => $s->id, 'vuelo' => $vuelo->id];
        });
        tenancy()->end();

        // El courier: Santa Cruz → La Paz por la aerolínea, una saca con 2 piezas y una pieza suelta.
        $this->empresa('courier-il-test');
        $cour = ['tenant' => $this->tenant, 'base' => $this->base];
        $this->tenant->update(['name' => 'Courier Rápido']);
        $this->usuario('desp@courier.test', 'despachador');
        $fc = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x']);
            [$scz, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('LPB', 'LPZ', 'La Paz')];
            $t = Transportista::create(['nombre' => 'Aerolínea Andina', 'abreviatura' => 'AAN', 'tipo_transporte' => 'AVION']);
            $it = Itinerario::create(['transportista_id' => $t->id, 'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $lpz->id,
                'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => '20:00', 'hora_corte' => '17:00', 'minutos_transito' => 65, 'vigente_desde' => '2026-01-01', 'costo' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = fn ($piezas) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id,
                'branch_id' => $scz->id, 'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'piezas' => $piezas]);
            [$g1, $g2] = [$guia([['peso_kg' => 4], ['peso_kg' => 6]]), $guia([['peso_kg' => 3]])];
            $codigos = fn (Guia $g) => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo')->all();

            return ['scz' => $scz->id, 'lpz' => $lpz->id, 'transportista' => $t->id, 'itinerario' => $it->id, 'g1' => $g1->id, 'g2' => $g2->id,
                'p1' => $codigos($g1), 'p2' => $codigos($g2)[0]];
        });
        tenancy()->end();
        $tc = $this->token('desp@courier.test');
        $log = "{$this->base}/log";

        // 1. El courier vincula su transportista y pide el convenio.
        $il = "{$log}/red/transportistas/{$fc['transportista']}/interlinea";
        $this->como($tc)->getJson($il)->assertOk()->assertJsonPath('data', null);
        $this->como($tc)->postJson($il, ['aerolinea' => 'no-existe'])->assertUnprocessable()->assertJsonValidationErrors('aerolinea');
        $this->como($tc)->postJson($il, ['aerolinea' => 'aero-il-test'])->assertOk()->assertJsonPath('data.estado', 'SOLICITADO')->assertJsonPath('data.aerolinea', 'Aerolínea Andina');

        // Saca + pieza suelta en un despacho a LPZ por la aerolínea.
        foreach ([...$fc['p1'], $fc['p2']] as $codigo) {
            $this->como($tc)->postJson("{$log}/lecturas", ['sucursal_id' => $fc['scz'], 'modo' => 'LLEGADA', 'codigo' => $codigo])->assertJsonPath('data.resultado', 'OK');
        }
        $saca = $this->como($tc)->postJson("{$log}/contenedores", ['sucursal_id' => $fc['scz'], 'sucursal_destino_id' => $fc['lpz'], 'tipo' => 'SACA'])->json('data');
        foreach ($fc['p1'] as $codigo) {
            $this->como($tc)->postJson("{$log}/contenedores/{$saca['id']}/piezas", ['codigo' => $codigo])->assertOk();
        }
        $this->como($tc)->postJson("{$log}/contenedores/{$saca['id']}/cerrar", ['precinto' => 'PR-9'])->assertOk();
        $d = $this->como($tc)->postJson("{$log}/despachos", ['sucursal_id' => $fc['scz'], 'transportista_id' => $fc['transportista'], 'itinerario_id' => $fc['itinerario'],
            'salida_en' => '2026-12-01 20:00'])->assertCreated()->json('data');
        $this->como($tc)->postJson("{$log}/despachos/{$d['id']}/items", ['codigo' => $saca['codigo']])->assertOk();
        $this->como($tc)->postJson("{$log}/despachos/{$d['id']}/items", ['codigo' => $fc['p2']])->assertOk();

        // 2. Sin convenio aprobado, la salida se rechaza (y el courier sigue en su empresa).
        $this->como($tc)->postJson("{$log}/despachos/{$d['id']}/salida")->assertUnprocessable()
            ->assertJsonPath('errors.transportista.0', 'Aerolínea Andina no tiene aprobado el convenio de interlínea con tu empresa (está SOLICITADO).');
        $this->como($tc)->getJson("{$log}/despachos/{$d['id']}")->assertOk()->assertJsonPath('data.estado', 'ABIERTO');

        // 3. La aerolínea aprueba: crea el cliente corporativo del courier a crédito.
        [$this->tenant, $this->base] = [$aero['tenant'], $aero['base']];
        $ta = $this->token('agente@aero.test');
        $air = "{$this->base}/air";
        $conv = $this->como($ta)->getJson("{$air}/interlinea/convenios?estado=SOLICITADO")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.empresa', 'Courier Rápido')->assertJsonPath('data.0.tipo', 'AEREO')->json('data.0.id');
        $this->como($ta)->postJson("{$air}/interlinea/convenios/{$conv}/aprobar", ['limite_credito' => 5000])->assertUnprocessable()->assertJsonValidationErrors('servicio_id');
        $this->como($ta)->postJson("{$air}/interlinea/convenios/{$conv}/aprobar", ['limite_credito' => 5000, 'servicio_id' => $fa['servicio']])->assertOk()
            ->assertJsonPath('data.estado', 'APROBADO');

        // 4. El courier da salida: la AWB se emite sola en la aerolínea.
        [$this->tenant, $this->base] = [$cour['tenant'], $cour['base']];
        $tc = $this->token('desp@courier.test');
        $this->como($tc)->getJson($il)->assertJsonPath('data.estado', 'APROBADO');
        $this->como($tc)->postJson("{$log}/despachos/{$d['id']}/salida")->assertOk()->assertJsonPath('data.estado', 'EN_TRANSITO');
        $awb = $this->como($tc)->getJson("{$log}/despachos?sucursal_id={$fc['scz']}")->assertOk()->json('data.0.interlinea_awb');
        $this->assertMatchesRegularExpression('/^930-\d{8}$/', (string) $awb);

        // 5. En la aerolínea: la AWB a crédito, marcada como interlínea en la planificación; inspección, vuelo y despegue.
        [$this->tenant, $this->base] = [$aero['tenant'], $aero['base']];
        $ta = $this->token('agente@aero.test');
        $p = "{$air}/vuelos/{$fa['vuelo']}/planificacion";
        $fila = $this->como($ta)->getJson($p)->assertOk()->assertJsonCount(1, 'data.pendientes')->assertJsonPath('data.pendientes.0.awb', $awb)
            ->assertJsonPath('data.pendientes.0.interlinea.courier', 'Courier Rápido')->assertJsonPath('data.pendientes.0.interlinea.sacas', 2)
            ->assertJsonPath('data.pendientes.0.piezas', 2)->json('data.pendientes.0');
        $guiaAwb = $fila['guia_id'];
        $this->aero($aero, function () use ($guiaAwb, $saca, $fc) {
            $g = Guia::find($guiaAwb);
            $this->assertSame(['CREDITO', 'Courier Rápido'], [$g->modalidad_pago, $g->cliente->nombre]);
            $this->assertEqualsCanonicalizing([$saca['codigo'], $fc['p2']], Pieza::where('guia_id', $g->id)->pluck('codigo')->all());
            $this->assertSame(100.0, (float) DB::table('cuenta_corriente_mov')->where('cliente_id', $g->cliente_id)->sum('importe'));
        });
        $this->como($ta)->postJson("{$air}/inspecciones", ['guia_id' => $guiaAwb, 'metodo' => 'RAYOS_X', 'resultado' => 'APROBADA'])->assertCreated();
        $this->como($ta)->postJson("{$p}/asignar", ['guia_ids' => [$guiaAwb], 'confirmar' => true])->assertOk();
        $this->como($ta)->postJson("{$air}/vuelos/{$fa['vuelo']}/cerrar")->assertOk();
        $this->como($ta)->postJson("{$air}/vuelos/{$fa['vuelo']}/despegue")->assertOk()->assertJsonPath('data.piezas', 2)->assertJsonPath('data.piezas_courier', 3);

        // 6. El tracking del courier se encadena: sus 3 piezas quedaron en vuelo.
        $cour['tenant']->run(function () use ($fc) {
            $this->assertSame(['VUE', 'VUE'], [Guia::find($fc['g1'])->estado, Guia::find($fc['g2'])->estado]);
            $this->assertSame(3, DB::table('evento_tracking')->where('estado', 'VUE')->where('descripcion', 'Vuelo BX501 VVI → LPB (Aerolínea Andina)')->count());
        });
        tenancy()->end();

        // 7. Destino: recepción de las sacas; no va por la entrega al público, sino por la pestaña Interlínea.
        $this->como($ta)->postJson("{$air}/vuelos/{$fa['vuelo']}/arribo")->assertOk();
        foreach ([$saca['codigo'], $fc['p2']] as $codigo) {
            $this->como($ta)->postJson("{$air}/vuelos/{$fa['vuelo']}/recepcion/lecturas", ['codigo' => $codigo])->assertOk()->assertJsonPath('data.resultado', 'OK');
        }
        $this->como($ta)->getJson("{$air}/entregas?sucursal_id={$fa['alto']}")->assertOk()->assertJsonCount(0, 'data');
        $this->como($ta)->getJson("{$air}/entregas/{$guiaAwb}")->assertUnprocessable()->assertJsonValidationErrors('guia');
        $this->como($ta)->getJson("{$air}/interlinea/entregas?sucursal_id={$fa['alto']}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.awb', $awb)->assertJsonPath('data.0.lista_para_entregar', true)->assertJsonPath('data.0.despacho', $d['numero']);
        $ent = "{$air}/interlinea/entregas/{$guiaAwb}";
        $firma = fn () => UploadedFile::fake()->image('firma.png');
        $this->como($ta)->post($ent, ['receptor_nombre' => 'Mensajero Courier', 'receptor_doc' => '5544332', 'sacas' => [$saca['codigo']], 'firma' => $firma()],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('errors.sacas.0', "Falta leer: {$fc['p2']}.");
        $this->como($ta)->post($ent, ['receptor_nombre' => 'Mensajero Courier', 'receptor_doc' => '5544332', 'sacas' => [$saca['codigo'], $fc['p2']], 'firma' => $firma()],
            ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.estado', 'ENTREGADA')->assertJsonPath('data.entregado_a', 'Mensajero Courier');
        $this->como($ta)->getJson("{$air}/interlinea/entregas?sucursal_id={$fa['alto']}")->assertJsonCount(0, 'data');

        // Suspender el convenio corta la interlínea.
        $this->como($ta)->postJson("{$air}/interlinea/convenios/{$conv}/estado", ['estado' => 'SUSPENDIDO', 'motivo' => 'Deuda vencida'])->assertOk()->assertJsonPath('data.estado', 'SUSPENDIDO');
        $this->como($ta)->postJson("{$air}/interlinea/convenios/{$conv}/estado", ['estado' => 'RECHAZADO'])->assertUnprocessable();
    }

    private function aero(array $aero, callable $fn): void
    {
        $aero['tenant']->run($fn);
        tenancy()->end();
    }
}
