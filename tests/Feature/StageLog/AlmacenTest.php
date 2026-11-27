<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Almacen;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Itinerario;
use App\Models\Pieza;
use App\Models\Transportista;
use App\Models\UbicacionAlmacen;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-06 Lecturas de almacén y LOG-08 Consolidación. */
class AlmacenTest extends StageAdminTestCase
{
    public function test_lecturas_de_almacen_y_consolidacion(): void
    {
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-almacen');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $b = fn ($cod, $abr, $nombre, $hub = false) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $nombre,
                'ciudad_id' => Ciudad::where('codigo', $cod)->value('id'), 'address' => 'x', 'es_hub_transito' => $hub]);
            [$scz, $cbb, $lpz] = [$b('VVI', 'SCZ', 'Santa Cruz'), $b('CBB', 'CBB', 'Cochabamba', true), $b('LPB', 'LPZ', 'La Paz')];
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            $it = fn ($o, $d, $sal, $corte, $min) => Itinerario::create(['transportista_id' => $t->id, 'sucursal_origen_id' => $o->id, 'sucursal_destino_id' => $d->id,
                'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => $sal, 'hora_corte' => $corte, 'minutos_transito' => $min, 'vigente_desde' => '2026-01-01']);
            $it($scz, $cbb, '18:00', '16:30', 480);
            $it($cbb, $lpz, '08:00', '07:00', 420);
            $almacen = Almacen::create(['sucursal_id' => $scz->id, 'nombre' => 'Central SCZ']);
            UbicacionAlmacen::create(['almacen_id' => $almacen->id, 'codigo' => 'A-01-1']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = fn ($s, $o, $d, $piezas) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $s->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => $o, 'destination_city' => $d, 'piezas' => $piezas]);
            $g1 = $guia($scz, 'Santa Cruz', 'La Paz', [['peso_kg' => 1], ['peso_kg' => 2]]);
            $g2 = $guia($scz, 'Santa Cruz', 'Santa Cruz', [['peso_kg' => 1]]);
            $g3 = $guia($lpz, 'La Paz', 'La Paz', [['peso_kg' => 1]]);
            $p = fn (Guia $g) => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->pluck('codigo')->all();

            return ['scz' => $scz->id, 'cbb' => $cbb->id, 'lpz' => $lpz->id, 'g1' => $g1->id, 'p1' => $p($g1), 'p2' => $p($g2), 'p3' => $p($g3)];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $l = "{$this->base}/log/lecturas";
        $leer = fn ($modo, $codigo, $extra = []) => $this->como($t)->postJson($l, ['sucursal_id' => $f['scz'], 'modo' => $modo, 'codigo' => $codigo] + $extra);

        // Llegada: OK (ALO), repetida en la sesión DUPLICADA, de otra sucursal AJENA, inexistente DESCONOCIDA.
        $sesion = $leer('LLEGADA', $f['p1'][0])->assertOk()->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.pieza.estado', 'ALO')
            ->assertJsonPath('data.pieza.guia.codigo_ruteo', 'LPB · CBB')->json('data.sesion');
        $leer('LLEGADA', $f['p1'][0], ['sesion' => $sesion])->assertJsonPath('data.resultado', 'DUPLICADA');
        $leer('LLEGADA', $f['p3'][0], ['sesion' => $sesion])->assertJsonPath('data.resultado', 'AJENA')
            ->assertJsonPath('data.mensaje', 'Esta pieza no es de esta sucursal: va a LPZ.');
        $leer('LLEGADA', 'XYZ-123', ['sesion' => $sesion])->assertJsonPath('data.resultado', 'DESCONOCIDA');

        // Ubicar: primero el estante, después las piezas (si no había llegado, también llega).
        $leer('UBICAR', $f['p1'][1], ['sesion' => $sesion])->assertJsonPath('data.resultado', 'SIN_UBICACION');
        $ubic = $leer('UBICAR', 'a-01-1', ['sesion' => $sesion])->assertJsonPath('data.resultado', 'UBICACION')->json('data.ubicacion.id');
        $leer('UBICAR', $f['p1'][1], ['sesion' => $sesion, 'ubicacion_id' => $ubic])->assertJsonPath('data.resultado', 'OK')
            ->assertJsonPath('data.pieza.estado', 'ALO')->assertJsonPath('data.pieza.ubicacion', 'A-01-1');
        $this->tenant->run(fn () => $this->assertSame('ALO', Guia::find($f['g1'])->estado));
        tenancy()->end();
        $this->como($t)->getJson("{$l}/sesiones/{$sesion}")->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.ubicacion', 'A-01-1')->assertJsonPath('data.0.destino', 'LPZ')->assertJsonPath('data.4.resultado', 'OK');

        // Consolidación: lo que espera, por próximo destino.
        $c = "{$this->base}/log/contenedores";
        $this->como($t)->getJson("{$c}?sucursal_id={$f['scz']}")->assertOk()->assertJsonPath('data.por_consolidar.0.abreviatura', 'CBB')
            ->assertJsonPath('data.por_consolidar.0.piezas', 2)->assertJsonPath('data.por_consolidar.0.peso_kg', 3);
        $aLpz = $this->como($t)->postJson($c, ['sucursal_id' => $f['scz'], 'sucursal_destino_id' => $f['lpz'], 'tipo' => 'SACA'])->assertCreated()
            ->assertJsonPath('data.codigo', 'LPZ-S-000001')->json('data.id');
        // Su próximo tramo va al hub CBB: alerta.
        $this->como($t)->postJson("{$c}/{$aLpz}/piezas", ['codigo' => $f['p1'][0]])->assertUnprocessable()
            ->assertJsonPath('codigo', 'NO_CORRESPONDE')->assertJsonPath('message', 'Esta pieza va a LPZ por el hub CBB; no corresponde a este contenedor.');
        $aCbb = $this->como($t)->postJson($c, ['sucursal_id' => $f['scz'], 'sucursal_destino_id' => $f['cbb'], 'tipo' => 'SACA'])->assertCreated()
            ->assertJsonPath('data.codigo', 'CBB-S-000002')->assertJsonPath('data.transporte.minutos_para_corte', 390)
            ->assertJsonPath('data.transporte.salida', '2026-12-01 18:00')->json('data.id');
        $this->como($t)->postJson("{$c}/{$aCbb}/piezas", ['codigo' => $f['p1'][0]])->assertOk()->assertJsonPath('data.resultado', 'OK')
            ->assertJsonPath('data.pieza.estado', 'CON')->assertJsonPath('data.contenedor.cantidad_piezas', 1);
        $this->como($t)->postJson("{$c}/{$aCbb}/piezas", ['codigo' => $f['p1'][0]])->assertOk()->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson("{$c}/{$aCbb}/piezas", ['codigo' => $f['p1'][1]])->assertOk()->assertJsonPath('data.pieza.ubicacion', null)
            ->assertJsonPath('data.contenedor.peso_kg', 3);
        $this->tenant->run(fn () => $this->assertSame('CON', Guia::find($f['g1'])->estado));
        tenancy()->end();
        $this->como($t)->postJson("{$c}/{$aLpz}/piezas", ['codigo' => $f['p1'][0], 'forzar' => true])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'La pieza ya está en CBB-S-000002: quitala de ahí primero.');

        // Quitar y volver a meter.
        $p2 = $this->tenant->run(fn () => Pieza::where('codigo', $f['p1'][1])->value('id'));
        tenancy()->end();
        $this->como($t)->deleteJson("{$c}/{$aCbb}/piezas/{$p2}")->assertOk()->assertJsonPath('data.cantidad_piezas', 1);
        $this->tenant->run(fn () => $this->assertSame('ALO', Pieza::find($p2)->estado));
        tenancy()->end();
        $this->como($t)->postJson("{$c}/{$aCbb}/piezas", ['codigo' => $f['p1'][1]])->assertOk();

        // Cerrar: vacío no; con precinto (peso = suma de piezas); cerrado no recibe más.
        $this->como($t)->postJson("{$c}/{$aLpz}/cerrar")->assertUnprocessable()->assertJsonValidationErrors('contenedor');
        $this->como($t)->postJson("{$c}/{$aCbb}/cerrar", ['precinto' => 'PR-0001'])->assertOk()
            ->assertJsonPath('data.estado', 'CERRADO')->assertJsonPath('data.peso_kg', 3)->assertJsonPath('data.precinto', 'PR-0001')
            ->assertJsonCount(2, 'data.piezas');
        $this->como($t)->postJson("{$c}/{$aCbb}/piezas", ['codigo' => $f['p2'][0]])->assertUnprocessable()->assertJsonValidationErrors('contenedor');
        $this->como($t)->get("{$c}/{$aCbb}/etiqueta")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->getJson("{$c}?sucursal_id={$f['scz']}")->assertJsonCount(2, 'data.contenedores')->assertJsonPath('data.por_consolidar', []);

        // Salida (a reparto): deja su ubicación.
        $s2 = $leer('UBICAR', $f['p2'][0], ['ubicacion_id' => $ubic])->assertJsonPath('data.pieza.ubicacion', 'A-01-1')->json('data.sesion');
        $leer('SALIDA', $f['p2'][0], ['sesion' => $s2])->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.pieza.ubicacion', null);

        // Permisos: el cajero no opera el almacén.
        $this->como($this->token('caja@log.test'))->postJson($l, ['sucursal_id' => $f['scz'], 'modo' => 'LLEGADA', 'codigo' => 'x'])
            ->assertForbidden()->assertJsonPath('permiso', 'almacen.operar');
    }
}
