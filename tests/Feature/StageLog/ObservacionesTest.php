<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Jobs\GenerateGuiaLabel;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use App\Support\Log\RecojosLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Flujo N de la especificación: el mensajero observa una caja "aérea" con baterías (MSG-19) y la
 * oficina divide la guía (LOG-17); también reclasificar, sin cambios y devolver.
 */
class ObservacionesTest extends StageAdminTestCase
{
    public function test_observar_dividir_reclasificar_y_resolver(): void
    {
        Storage::fake('local');
        Bus::fake([SendWhatsAppPlantilla::class, GenerateGuiaLabel::class]);
        $this->empresa('test-log-observaciones');
        $moto = $this->usuario('moto@obs.test', 'mensajero');
        $this->usuario('desp@obs.test', 'despachador');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 5]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'celular' => '70011122']);
            $guia = fn (int $n) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'servicio_id' => $servicio->id,
                'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'x', 'recipient_name' => 'Ana', 'recipient_phone' => '7', 'recipient_address' => 'y',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'modalidad_pago' => 'CREDITO',
                'piezas' => array_fill(0, $n, ['peso_kg' => 2, 'tipo_envio' => 'CAJA_AEREA', 'descripcion' => 'Ropa'])]);
            $g = $guia(3);
            $d = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Av. 6 de Agosto', 'numero' => '2100', 'punto' => [-63.19, -17.79]]);
            $s = SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $d->id, 'sucursal_id' => $scz->id, 'ventana_desde' => now()->addHour(), 'ventana_hasta' => now()->addHours(2)]);
            app(RecojosLog::class)->asignar($s, User::find($moto), User::find($moto));
            DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $s->id, 'guia_id' => $g->id]);
            $otra = $guia(1);
            $salida = $guia(2);
            DB::table('guia')->where('id', $salida->id)->update(['estado' => 'HUB']);
            $piezas = fn ($x) => Pieza::where('guia_id', $x->id)->orderBy('nro_pieza')->get(['id', 'codigo'])->toArray();

            return ['scz' => $scz->id, 'g' => $g->id, 'numero' => $g->numero, 'p' => $piezas($g), 'otra' => $piezas($otra), 'salida' => $piezas($salida),
                'total' => (float) $g->importe_total];
        });
        tenancy()->end();
        [$p1, $p2, $p3] = $f['p'];
        $tm = $this->token('moto@obs.test');
        $m = "{$this->base}/mensajero/observaciones";

        // MSG-19: tipos, foto obligatoria, nota de voz opcional; solo piezas de sus tareas.
        $this->como($tm)->getJson("{$m}/tipos")->assertOk()->assertJsonCount(7, 'data');
        $this->como($tm)->postJson($m, ['pieza_id' => $p2['id'], 'tipo' => 'CONTENIDO_SOLO_TERRESTRE', 'detalle' => 'Tiene baterías'])->assertUnprocessable()->assertJsonValidationErrors('foto');
        $obs = $this->como($tm)->post($m, ['pieza_id' => $p2['id'], 'tipo' => 'CONTENIDO_SOLO_TERRESTRE', 'detalle' => 'Caja aérea con baterías de litio',
            'foto' => UploadedFile::fake()->image('caja.jpg'), 'nota_voz' => UploadedFile::fake()->create('nota.m4a', 20, 'audio/mp4')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.mensaje', 'Observación enviada a la oficina')->json('data.id');
        $this->como($tm)->post($m, ['codigo' => $f['otra'][0]['codigo'], 'tipo' => 'OTRO', 'detalle' => 'x', 'foto' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json'])
            ->assertNotFound()->assertJsonPath('codigo', 'NO_ES_TUYA');

        // LOG-17: bandeja, detalle con las piezas, foto y nota de voz.
        $td = $this->token('desp@obs.test');
        $l = "{$this->base}/log/observaciones";
        $this->como($td)->getJson("{$l}?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.origen', 'MENSAJERO')
            ->assertJsonPath('data.0.reportada_por', 'Moto')->assertJsonPath('data.0.cliente', 'Tienda Kantuta')->assertJsonPath('data.0.division_bloqueada', false);
        $this->como($td)->getJson("{$l}/{$obs}")->assertOk()->assertJsonCount(3, 'data.piezas')->assertJsonPath('data.piezas.1.observada', true)
            ->assertJsonPath('data.piezas.1.contenido', 'Ropa');
        $this->como($td)->get("{$l}/{$obs}/foto")->assertOk();
        $this->como($td)->get("{$l}/{$obs}/nota-voz")->assertOk();

        // Vista previa y división: la pieza 2 pasa a una guía nueva como caja terrestre.
        $vista = $this->como($td)->postJson("{$l}/{$obs}/division/vista", ['piezas' => [$p2['id']], 'tipo_envio' => 'CAJA_TERRESTRE'])->assertOk()
            ->assertJsonPath('data.antes.piezas', 3)->assertJsonPath('data.despues.original.piezas', 2)->assertJsonPath('data.despues.nueva.piezas', 1)
            ->assertJsonPath('data.despues.nueva.tipo_envio', 'CAJA_TERRESTRE')->json('data');
        $this->assertEqualsWithDelta($vista['despues']['original']['total'] + $vista['despues']['nueva']['total'] - $vista['antes']['total'], $vista['diferencia'], 0.001);
        $this->como($td)->postJson("{$l}/{$obs}/dividir", ['piezas' => [$p2['id']], 'tipo_envio' => 'CAJA_TERRESTRE'])->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($td)->postJson("{$l}/{$obs}/dividir", ['piezas' => [$p1['id'], $p2['id'], $p3['id']], 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $this->como($td)->postJson("{$l}/{$obs}/dividir", ['piezas' => [$f['otra'][0]['id']], 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $r = $this->como($td)->postJson("{$l}/{$obs}/dividir", ['piezas' => [$p2['id']], 'tipo_envio' => 'CAJA_TERRESTRE', 'motivo' => 'Baterías: solo por tierra'])
            ->assertCreated()->assertJsonCount(2, 'data.original.piezas')->assertJsonCount(1, 'data.nueva.piezas')
            ->assertJsonPath('data.observacion.estado', 'RESUELTA')->assertJsonPath('data.observacion.resolucion', 'DIVIDIDA')
            ->assertJsonPath('data.diferencia', $vista['diferencia'])->json('data');
        $this->assertStringEndsWith('-1/2', $r['original']['piezas'][0]);
        $this->assertStringEndsWith('-2/2', $r['original']['piezas'][1]);
        $this->assertStringEndsWith('-1/1', $r['nueva']['piezas'][0]);
        $this->assertSame($r['nueva']['numero'], $r['observacion']['guia_nueva']['numero']);
        Bus::assertDispatched(SendWhatsAppPlantilla::class, fn ($j) => $j->claveConfig === 'plantilla_guia_dividida');
        Bus::assertDispatched(GenerateGuiaLabel::class, 5); // 3 al crear las guías + las 2 de la división
        $this->tenant->run(function () use ($f, $p2, $r) {
            $nueva = Guia::find($r['nueva']['id']);
            $this->assertSame(['CAJA_TERRESTRE', 'TERRESTRE', $f['g'], 1], [Pieza::find($p2['id'])->tipo_envio, $nueva->modo_transporte, $nueva->dividida_de_id, $nueva->total_piezas]);
            $this->assertSame(['AEREO', 2], [Guia::find($f['g'])->modo_transporte, Guia::find($f['g'])->total_piezas]);
            $this->assertSame(1, DB::table('solicitud_recojo_guia')->where('guia_id', $nueva->id)->count());
            $this->assertSame(1, $nueva->eventos()->count());
        });
        tenancy()->end();
        $this->como($td)->postJson("{$l}/{$obs}/dividir", ['piezas' => [$p1['id']], 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('observacion');

        // "Nueva observación" de la oficina y reclasificar la guía completa.
        $o2 = $this->como($td)->postJson($l, ['codigo' => $r['original']['piezas'][0], 'tipo' => 'TIPO_ENVIO_INCORRECTO', 'detalle' => 'Es todo terrestre'])->assertCreated()
            ->assertJsonPath('data.origen', 'LOG')->json('data.id');
        $this->como($td)->postJson("{$l}/{$o2}/reclasificar", ['tipo_envio' => 'CAJA_TERRESTRE', 'motivo' => 'Todo por tierra'])->assertOk()
            ->assertJsonPath('data.observacion.resolucion', 'RECLASIFICADA');
        $this->assertSame(['CAJA_TERRESTRE'], $this->tenant->run(fn () => Pieza::where('guia_id', $f['g'])->distinct()->pluck('tipo_envio')->all()));
        tenancy()->end();

        // Sin cambios; devolver al remitente; la guía que ya salió de origen no se divide.
        $o3 = $this->como($td)->postJson($l, ['codigo' => $f['otra'][0]['codigo'], 'tipo' => 'EMBALAJE_INADECUADO', 'detalle' => 'Caja rota'])->json('data.id');
        $this->como($td)->postJson("{$l}/{$o3}/resolver", ['resolucion' => 'DEVUELTA', 'motivo' => 'El cliente la reembala'])->assertOk()->assertJsonPath('data.resolucion', 'DEVUELTA')
            ->assertJsonPath('data.guia.estado', 'DEV');
        $o4 = $this->como($td)->postJson($l, ['codigo' => $f['salida'][0]['codigo'], 'tipo' => 'DANADO', 'detalle' => 'Golpe'])->assertJsonPath('data.division_bloqueada', true)->json('data.id');
        $this->como($td)->postJson("{$l}/{$o4}/dividir", ['piezas' => [$f['salida'][0]['id']], 'motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('guia');
        $this->como($td)->postJson("{$l}/{$o4}/resolver", ['resolucion' => 'SIN_CAMBIO', 'motivo' => 'Golpe leve'])->assertOk()->assertJsonPath('data.estado', 'RESUELTA');
        $this->como($td)->getJson("{$l}?sucursal_id={$f['scz']}")->assertJsonCount(0, 'data');
        $this->como($td)->getJson("{$l}?estado=RESUELTA")->assertJsonCount(4, 'data');

        $this->como($tm)->getJson($l)->assertForbidden();
    }
}
