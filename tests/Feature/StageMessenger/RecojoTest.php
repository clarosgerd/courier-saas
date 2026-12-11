<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use App\Support\Log\RecojosLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-12 Recojo con validación, MSG-13 Recojo sin pre-guía, MSG-14 Etiquetas ZPL. */
class RecojoTest extends StageAdminTestCase
{
    public function test_recojo_con_re_peso_cobro_guia_nueva_etiquetas_y_fallido(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 19:00:00'));
        $this->empresa('test-msg-recojo');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $servicio = Servicio::create(['codigo' => 'EST', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL']);
            $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 0, 'peso_hasta' => 5, 'importe_base' => 45]);
            TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 5, 'importe_base' => 60]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'celular' => '70011122']);
            $recojo = function () use ($cliente, $vvi, $scz, $moto) {
                $d = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Av. 6 de Agosto', 'numero' => '2100', 'punto' => [-63.19, -17.79]]);
                $s = SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $d->id, 'sucursal_id' => $scz->id,
                    'ventana_desde' => '2026-12-01 16:00:00', 'ventana_hasta' => '2026-12-01 17:00:00']);

                return [$s, app(RecojosLog::class)->asignar($s, User::find($moto), User::find($moto))->id];
            };
            [$sol, $tarea] = $recojo();
            [, $tarea2] = $recojo();
            $preguia = function ($nombre, $modalidad, $medio) use ($cliente, $scz, $servicio, $sol) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'WEB', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'servicio_id' => $servicio->id,
                    'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                    'recipient_address' => "Calle {$nombre}", 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'modalidad_pago' => $modalidad,
                    'piezas' => [['peso_kg' => 2]]]);
                DB::table('guia')->where('id', $g->id)->update(['estado' => 'RAS', 'medio_pago_previsto' => $medio]);
                DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => 'RAS']);
                DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $sol->id, 'guia_id' => $g->id]);

                return ['id' => $g->id, 'numero' => $g->numero, 'codigo' => Pieza::where('guia_id', $g->id)->value('codigo'), 'total' => (float) $g->importe_total];
            };

            return ['tarea' => $tarea, 'tarea2' => $tarea2, 'servicio' => $servicio->id,
                'g1' => $preguia('Uno', 'PREPAGO', 'MENSAJERO'), 'g2' => $preguia('Dos', 'CREDITO', 'CREDITO'), 'g3' => $preguia('Tres', 'PREPAGO', 'MENSAJERO')];
        });
        tenancy()->end();
        $this->assertSame(45.0, $f['g1']['total']);
        $tok = $this->token('moto@msg.test');
        $r = "{$this->base}/mensajero/tareas/{$f['tarea']}/recojo";

        // MSG-07 del recojo: cada pre-guía trae lo que se cobra y si es asegurada.
        $this->como($tok)->getJson("{$this->base}/mensajero/tareas/{$f['tarea']}")->assertOk()
            ->assertJsonPath('data.guias.0.por_cobrar.0.importe', 45)->assertJsonPath('data.guias.0.asegurado', false)->assertJsonPath('data.guias.1.por_cobrar', []);

        // Re-peso: pesa 8 kg → Bs 60; sin la aceptación del cliente no se guarda nada.
        $medir = fn ($g, $kg, $extra = []) => $this->como($tok)->postJson("{$r}/guias/{$g['id']}/medidas", ['piezas' => [['codigo' => $g['codigo'], 'peso_kg' => $kg]]] + $extra);
        $medir($f['g1'], 8)->assertStatus(409)->assertJsonPath('codigo', 'REQUIERE_ACEPTACION')->assertJsonPath('antes', 45)->assertJsonPath('ahora', 60);
        $this->tenant->run(fn () => $this->assertEquals(2, Pieza::where('codigo', $f['g1']['codigo'])->value('peso_kg')));
        tenancy()->end();
        $medir($f['g1'], 8, ['cliente_acepta' => true])->assertOk()->assertJsonPath('data.cambio', true)->assertJsonPath('data.ahora', 60)
            ->assertJsonPath('data.por_cobrar.0.importe', 60);
        $medir($f['g2'], 2)->assertOk()->assertJsonPath('data.cambio', false)->assertJsonPath('data.por_cobrar', []);
        $this->como($tok)->postJson("{$r}/guias/{$f['g2']['id']}/medidas", ['piezas' => [['codigo' => 'OTRA-1', 'peso_kg' => 1]]])->assertUnprocessable();

        // Al contado: no se completa sin cobrar.
        $this->como($tok)->postJson("{$r}/completar", ['guias' => [$f['g1']['id'], $f['g2']['id']]])->assertUnprocessable()->assertJsonPath('codigo', 'COBRO_PENDIENTE');
        $this->como($tok)->postJson("{$r}/guias/{$f['g1']['id']}/cobros", ['medio' => 'EFECTIVO', 'recibido' => 100])->assertCreated()
            ->assertJsonPath('data.cambio', 40)->assertJsonPath('data.por_cobrar', []);

        // MSG-13: un envío que el cliente no cargó, por cobrar al destinatario.
        $nueva = $this->como($tok)->postJson("{$r}/guias", ['destinatario_nombre' => 'Carla', 'destinatario_celular' => '72222222', 'ciudad_destino' => 'Santa Cruz',
            'direccion' => 'Calle Nueva 1', 'servicio_id' => $f['servicio'], 'piezas' => [['peso_kg' => 1]], 'modalidad_pago' => 'COLLECT'])->assertCreated()
            ->assertJsonPath('data.estado', 'REC')->assertJsonPath('data.importe_total', 45)->assertJsonPath('data.por_cobrar', [])->assertJsonPath('data.piezas_detalle.0.nro', 1)->json('data');

        // "Recojo completado": la tercera pre-guía no la entregó → vuelve a borrador.
        $this->como($tok)->postJson("{$r}/completar", ['guias' => [$f['g1']['id'], $f['g2']['id'], $nueva['id']], 'lat' => -17.79, 'lng' => -63.19])->assertOk()
            ->assertJsonPath('data.estado', 'COMPLETADA')->assertJsonPath('data.recojo_estado', 'RECOGIDA');
        $this->tenant->run(function () use ($f) {
            $this->assertSame('REC', Guia::find($f['g1']['id'])->estado);
            $this->assertSame('PRE', Guia::find($f['g3']['id'])->estado);
            $this->assertSame(2, DB::table('solicitud_recojo_guia')->whereIn('guia_id', [$f['g1']['id'], $f['g2']['id']])->count());
            $this->assertSame(0, DB::table('solicitud_recojo_guia')->where('guia_id', $f['g3']['id'])->count());
        });
        tenancy()->end();
        $medir($f['g1'], 3)->assertUnprocessable()->assertJsonValidationErrors('tarea');

        // MSG-14: ZPL de la etiqueta.
        $zpl = $this->como($tok)->get("{$this->base}/mensajero/guias/{$f['g1']['id']}/etiqueta")->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8')->getContent();
        $this->assertStringStartsWith('^XA', $zpl);
        $this->assertStringContainsString($f['g1']['codigo'], $zpl);
        $this->assertStringContainsString('Bulto 1 de 1 - 8 kg', $zpl);
        $this->assertStringContainsString('PAGADO', $zpl);

        // Recojo fallido.
        $r2 = "{$this->base}/mensajero/tareas/{$f['tarea2']}/recojo";
        $this->como($tok)->post("{$r2}/fallido", ['motivo' => 'Local cerrado', 'foto' => UploadedFile::fake()->image('fachada.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.estado', 'FALLIDA')->assertJsonPath('data.recojo_estado', 'FALLIDA');
        $this->como($tok)->getJson("{$this->base}/mensajero/hoy")->assertJsonPath('data.resumen.completadas', 1)->assertJsonPath('data.resumen.fallidas', 1)
            ->assertJsonPath('data.efectivo_del_dia', 60);
    }
}
