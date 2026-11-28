<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\CobroQr;
use App\Models\Guia;
use App\Models\Jornada;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Support\Pagos\CobrosQr;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-08/09/10/11 Entrega con prueba, cobro y entrega fallida. */
class EntregaTest extends StageAdminTestCase
{
    public function test_cobro_entrega_con_prueba_y_entrega_fallida(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 15:00:00'));
        $this->empresa('test-msg-entrega');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $this->usuario('desp@msg.test', 'despachador');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $jornada = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'estado' => 'EN_CURSO',
                'publicada_en' => now()->format('Y-m-d H:i:s')]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'nro_documento' => '1234567']);
            $guia = fn ($nombre, $extra, $n = 1) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => array_fill(0, $n, ['peso_kg' => 1])] + $extra);
            $g1 = $guia('Uno', ['payment_type' => 'cod', 'cod_amount' => 150], 2);
            $g2 = $guia('Dos', ['modalidad_pago' => 'COLLECT']);
            DB::table('guia')->where('id', $g2->id)->update(['importe_total' => 85]);
            $g3 = $guia('Tres', []);
            $ids = [];
            foreach ([$g1, $g2, $g3] as $i => $g) {
                DB::table('pieza')->where('guia_id', $g->id)->update(['estado' => 'RUT']);
                DB::table('guia')->where('id', $g->id)->update(['estado' => 'RUT']);
                $ids[] = Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $moto,
                    'estado' => 'EN_CAMINO', 'punto' => [-63.180, -17.780]])->id;
            }

            return ['t' => $ids, 'g1' => $g1->id, 'g2' => $g2->id, 'g3' => $g3->id,
                'p1' => Pieza::where('guia_id', $g1->id)->pluck('codigo')->all(), 'p2' => Pieza::where('guia_id', $g2->id)->pluck('codigo')->all()];
        });
        tenancy()->end();
        $tok = $this->token('moto@msg.test');
        $m = "{$this->base}/mensajero/tareas";
        [$t1, $t2, $t3] = $f['t'];
        $foto = fn () => UploadedFile::fake()->image('paquete.jpg');
        $entregar = fn ($tarea, array $extra) => $this->como($tok)->post("{$m}/{$tarea}/entrega", $extra + [
            'receptor' => 'DESTINATARIO', 'fotos' => [$foto()], 'foto_tipo' => 'PERSONA', 'firma' => UploadedFile::fake()->image('firma.png'),
            'lat' => -17.7801, 'lng' => -63.1801,
        ], ['Accept' => 'application/json']);

        // COD: no se entrega sin cobrar; efectivo con cambio.
        $entregar($t1, ['piezas' => $f['p1']])->assertUnprocessable()->assertJsonPath('codigo', 'COBRO_PENDIENTE');
        $this->como($tok)->postJson("{$m}/{$t1}/cobros", ['concepto' => 'COD', 'medio' => 'EFECTIVO', 'recibido' => 100])->assertUnprocessable()->assertJsonValidationErrors('recibido');
        $this->como($tok)->postJson("{$m}/{$t1}/cobros", ['concepto' => 'COD', 'medio' => 'EFECTIVO', 'recibido' => 200])->assertCreated()
            ->assertJsonPath('data.cambio', 50)->assertJsonPath('data.pendiente', []);

        // Entrega: todas las piezas; lejos del punto pide motivo.
        $entregar($t1, ['piezas' => [$f['p1'][0]]])->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $entregar($t1, ['piezas' => $f['p1'], 'lat' => -17.79, 'lng' => -63.19])->assertUnprocessable()->assertJsonPath('codigo', 'LEJOS_DEL_PUNTO')
            ->assertJsonPath('distancia_m', fn ($d) => $d > 1000);
        $entregar($t1, ['piezas' => $f['p1'], 'lat' => -17.79, 'lng' => -63.19, 'motivo_distancia' => 'El cliente me esperó en la esquina',
            'observaciones' => 'Cliente revisó el contenido'])->assertOk()->assertJsonPath('data.estado', 'COMPLETADA')->assertJsonPath('data.guia_estado', 'ENT');
        $entregar($t1, ['piezas' => $f['p1']])->assertUnprocessable()->assertJsonValidationErrors('tarea');
        $this->tenant->run(function () use ($f) {
            $g = Guia::find($f['g1']);
            $this->assertNotNull($g->entregada_en);
            $i = DB::table('intento_entrega')->where('guia_id', $g->id)->first();
            $this->assertSame(['ENTREGADO', 'Uno'], [$i->resultado, $i->receptor_nombre]);
            $ev = DB::table('evento_tracking')->where('guia_id', $g->id)->where('estado', 'ENT')->first();
            $ref = json_decode($ev->referencia, true);
            $this->assertSame('El cliente me esperó en la esquina', $ref['motivo_distancia']);
            Storage::disk('local')->assertExists($ref['fotos'][0]);
            Storage::disk('local')->assertExists($ref['firma']);
        });
        tenancy()->end();

        // StageLOG ve la evidencia (foto y firma) desde el detalle interno de la guía; solo archivos de esa guía.
        $tDesp = $this->token('desp@msg.test');
        $ent = collect($this->como($tDesp)->getJson("{$this->base}/log/guias/{$f['g1']}")->assertOk()->json('data.tracking'))->firstWhere('estado', 'ENT');
        $this->assertSame(['FOTO', 'FIRMA'], array_column($ent['archivos'], 'tipo'));
        $this->como($tDesp)->get("{$this->base}{$ent['archivos'][0]['url']}")->assertOk();
        $this->como($tDesp)->getJson("{$this->base}/log/guias/{$f['g2']}/evidencia?path=".rawurlencode($ent['archivos'][0]['path']))->assertNotFound();
        $this->como($tDesp)->getJson("{$this->base}/log/guias/{$f['g1']}/evidencia?path=".rawurlencode('pod/'.$f['g1'].'/../../.env'))->assertNotFound();

        // COLLECT por QR: el cliente paga y la app ve "Pago recibido"; otra persona recibe (con CI y relación), foto de puerta sin firma.
        $qr = $this->como($tok)->postJson("{$m}/{$t2}/cobros", ['concepto' => 'FLETE', 'medio' => 'QR'])->assertCreated()
            ->assertJsonPath('data.importe', 85)->assertJsonPath('data.qr.estado', 'ESPERANDO')->json('data.qr.codigo');
        $this->tenant->run(fn () => app(CobrosQr::class)->confirmar(CobroQr::where('codigo', $qr)->first(), 'BNB-778'));
        tenancy()->end();
        $this->como($tok)->getJson("{$m}/{$t2}/cobros/{$qr}")->assertOk()->assertJsonPath('data.estado', 'PAGADO')->assertJsonPath('data.pendiente', []);
        $entregar($t2, ['piezas' => $f['p2'], 'receptor' => 'OTRO', 'nombre' => 'Portero'])->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $this->como($tok)->post("{$m}/{$t2}/entrega", ['receptor' => 'OTRO', 'nombre' => 'Juan Portero', 'documento' => '998877', 'relacion' => 'Portero',
            'piezas' => $f['p2'], 'fotos' => [$foto()], 'foto_tipo' => 'PUERTA', 'lat' => -17.78, 'lng' => -63.18], ['Accept' => 'application/json'])->assertOk();
        $this->tenant->run(function () use ($f, $moto) {
            $p = Pago::where('guia_id', $f['g2'])->first();
            $this->assertSame(['FLETE', 'QR', $moto], [$p->concepto, $p->medio, $p->cobrado_por]);
            $this->assertNotNull($p->jornada_id);
        });
        tenancy()->end();

        // Entrega fallida: motivo y foto de la fachada.
        $this->como($tok)->getJson("{$this->base}/mensajero/motivos")->assertOk()->assertJsonCount(6, 'data');
        $this->como($tok)->post("{$m}/{$t3}/fallida", ['motivo' => 'AUS'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('foto');
        $this->como($tok)->post("{$m}/{$t3}/fallida", ['motivo' => 'AUS', 'foto' => $foto(), 'nota' => 'Nadie en casa', 'llame' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.estado', 'FALLIDA')->assertJsonPath('data.guia_estado', 'NEN');
        $this->tenant->run(fn () => $this->assertSame(1, Guia::find($f['g3'])->intentos_entrega));
        tenancy()->end();

        $this->como($tok)->getJson("{$this->base}/mensajero/hoy")->assertJsonPath('data.resumen.completadas', 2)->assertJsonPath('data.resumen.fallidas', 1)
            ->assertJsonPath('data.efectivo_del_dia', 150)->assertJsonPath('data.resumen.progreso_pct', 100);
    }
}
