<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Almacen;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Excepcion;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\ZonaAlmacen;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-16 Inventarios. */
class InventariosTest extends StageAdminTestCase
{
    public function test_inventario_por_zona_conteo_resultados_y_cierre(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-inventarios');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $alm = Almacen::create(['sucursal_id' => $scz->id, 'nombre' => 'Central SCZ']);
            $za = ZonaAlmacen::create(['almacen_id' => $alm->id, 'codigo' => 'A', 'nombre' => 'Zona A']);
            $zb = ZonaAlmacen::create(['almacen_id' => $alm->id, 'codigo' => 'B', 'nombre' => 'Zona B']);
            $u = fn ($z, $cod) => UbicacionAlmacen::create(['almacen_id' => $alm->id, 'zona_id' => $z->id, 'codigo' => $cod])->id;
            [$a1, $a2, $b1] = [$u($za, 'A-01'), $u($za, 'A-02'), $u($zb, 'B-01')];
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $pieza = function ($ubicacion) use ($cliente, $scz) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => [['peso_kg' => 1]]]);
                $p = Pieza::where('guia_id', $g->id)->first();
                $p->update(['estado' => 'ALO', 'ubicacion_id' => $ubicacion]);

                return $p->codigo;
            };

            return ['scz' => $scz->id, 'alm' => $alm->id, 'za' => $za->id, 'zb' => $zb->id, 'a1' => $a1, 'a2' => $a2,
                'p1' => $pieza($a1), 'p2' => $pieza($a1), 'p3' => $pieza($a2), 'p4' => $pieza($b1), 'p5' => $pieza(null)];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $u = "{$this->base}/log/inventarios";

        // Nuevo inventario de la zona A: espera 3 piezas.
        $inv = $this->como($t)->postJson($u, ['almacen_id' => $f['alm'], 'zona_id' => $f['za'], 'tipo' => 'PARCIAL'])->assertCreated()
            ->assertJsonPath('data.alcance', ['tipo' => 'ZONA', 'codigo' => 'A'])->assertJsonPath('data.contador.texto', '0 de 3')
            ->assertJsonPath('data.pendientes.0', ['ubicacion' => 'A-01', 'piezas' => [$f['p1'], $f['p2']]])->json('data.id');
        // Otro sobre las mismas ubicaciones no; sobre la zona B sí.
        $this->como($t)->postJson($u, ['almacen_id' => $f['alm']])->assertUnprocessable()->assertJsonValidationErrors('almacen_id');
        $invB = $this->como($t)->postJson($u, ['almacen_id' => $f['alm'], 'zona_id' => $f['zb']])->assertCreated()->json('data.id');
        $this->como($t)->postJson("{$u}/{$invB}/anular", ['observaciones' => 'Se cuenta mañana'])->assertOk()->assertJsonPath('data.estado', 'ANULADO');

        // Conteo: primero la ubicación (dentro del alcance), después las piezas.
        $l = "{$u}/{$inv}/lecturas";
        $this->como($t)->postJson($l, ['codigo' => $f['p1']])->assertOk()->assertJsonPath('data.resultado', 'SIN_UBICACION');
        $this->como($t)->postJson($l, ['codigo' => 'B-01'])->assertJsonPath('data.resultado', 'FUERA_DE_ALCANCE');
        $ub = $this->como($t)->postJson($l, ['codigo' => 'a-01'])->assertJsonPath('data.resultado', 'UBICACION')->json('data.ubicacion.id');
        $this->como($t)->postJson($l, ['codigo' => $f['p1'], 'ubicacion_id' => $ub])->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.contador.texto', '1 de 3');
        $this->como($t)->postJson($l, ['codigo' => $f['p1'], 'ubicacion_id' => $ub])->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson($l, ['codigo' => $f['p3'], 'ubicacion_id' => $ub])->assertJsonPath('data.resultado', 'MAL_UBICADA')
            ->assertJsonPath('data.mensaje', 'Mal ubicada: el sistema la tenía en A-02.');
        $this->como($t)->postJson($l, ['codigo' => $f['p5'], 'ubicacion_id' => $ub])->assertJsonPath('data.resultado', 'SOBRANTE');
        $this->como($t)->postJson($l, ['codigo' => 'NADA-1', 'ubicacion_id' => $ub])->assertJsonPath('data.resultado', 'DESCONOCIDA')
            ->assertJsonPath('data.contador.texto', '2 de 3')
            ->assertJsonPath('data.contador.resultados', ['ok' => 1, 'faltantes' => 1, 'sobrantes' => 1, 'mal_ubicadas' => 1]);
        $this->como($t)->getJson("{$u}/{$inv}")->assertOk()->assertJsonPath('data.pendientes', [['ubicacion' => 'A-01', 'piezas' => [$f['p2']]]]);

        // Resultados por pestaña.
        $this->como($t)->getJson("{$u}/{$inv}/items?resultado=MAL_UBICADA")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.esperada', 'A-02')->assertJsonPath('data.0.encontrada', 'A-01');
        $this->como($t)->getJson("{$u}/{$inv}/items")->assertJsonCount(4, 'data');

        // Corregir ubicación en masa (mal ubicada y sobrante), excepción por el faltante (una sola vez).
        $this->como($t)->postJson("{$u}/{$inv}/corregir-ubicacion")->assertOk()->assertJsonPath('data.corregidas', 2);
        $this->como($t)->postJson("{$u}/{$inv}/excepciones")->assertOk()->assertJsonPath('data.excepciones', 1);
        $this->como($t)->postJson("{$u}/{$inv}/excepciones")->assertOk()->assertJsonPath('data.excepciones', 0);
        $this->tenant->run(function () use ($f) {
            $this->assertSame($f['a1'], Pieza::where('codigo', $f['p3'])->value('ubicacion_id'));
            $this->assertSame($f['a1'], Pieza::where('codigo', $f['p5'])->value('ubicacion_id'));
            $e = Excepcion::first();
            $this->assertSame(['SIN_LECTURA', 'ALTA', Pieza::where('codigo', $f['p2'])->value('id')], [$e->tipo, $e->severidad, $e->pieza_id]);
        });
        tenancy()->end();

        // Excel, cerrar con observaciones; cerrado no cuenta más.
        $this->como($t)->get("{$u}/{$inv}/excel")->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->como($t)->postJson("{$u}/{$inv}/cerrar", ['observaciones' => 'Falta una pieza en A-01'])->assertOk()
            ->assertJsonPath('data.estado', 'CERRADO')->assertJsonPath('data.observaciones', 'Falta una pieza en A-01')->assertJsonPath('data.pendientes', []);
        $this->como($t)->postJson($l, ['codigo' => $f['p2'], 'ubicacion_id' => $ub])->assertUnprocessable()->assertJsonValidationErrors('inventario');

        // Lista con resultados y almacenes para "Nuevo inventario".
        $this->como($t)->getJson("{$u}?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(2, 'data.inventarios')
            ->assertJsonPath('data.inventarios.1.contador.resultados.faltantes', 1)->assertJsonPath('data.inventarios.1.responsable', 'Desp')
            ->assertJsonPath('data.almacenes.0.zonas.1.codigo', 'B');

        // Permisos.
        $this->como($this->token('caja@log.test'))->getJson("{$u}?sucursal_id={$f['scz']}")->assertForbidden()->assertJsonPath('permiso', 'almacen.operar');
    }
}
