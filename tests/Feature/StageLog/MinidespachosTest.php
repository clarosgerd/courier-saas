<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Flujo O de la especificación: LOG-18 arma el minidespacho de reparto de mañana, MSG-05 lo recibe
 * (aleatoria que pasa a física; teórica) y LOG-19 recibe el de recolección en la playa de descarga.
 */
class MinidespachosTest extends StageAdminTestCase
{
    public function test_armado_recepcion_del_mensajero_y_playa_de_descarga(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 22:00:00'));
        $this->empresa('test-log-minidespachos');
        $juan = $this->usuario('juan@md.test', 'mensajero');
        $luis = $this->usuario('luis@md.test', 'mensajero');
        $this->usuario('desp@md.test', 'despachador');
        $f = $this->tenant->run(function () use ($juan, $luis) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            foreach ([$juan, $luis] as $u) {
                User::find($u)->sucursales()->sync([$scz->id]);
            }
            $alm = DB::table('almacen')->insertGetId(['sucursal_id' => $scz->id, 'nombre' => 'Central']);
            $zona = DB::table('zona_almacen')->insertGetId(['almacen_id' => $alm, 'codigo' => 'R', 'nombre' => 'Reparto', 'tipo' => 'REPARTO']);
            DB::table('ubicacion_almacen')->insert(['almacen_id' => $alm, 'zona_id' => $zona, 'codigo' => 'R-01']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $ruta = fn ($u) => Ruta::create(['user_id' => $u, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-02', 'publicada_en' => now()->format('Y-m-d H:i:s')]);
            [$rJuan, $rLuis] = [$ruta($juan), $ruta($luis)];
            $guia = function (string $nombre, int $piezas, Ruta $r, int $orden, string $modalidad = 'PREPAGO') use ($cliente, $scz) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'modalidad_pago' => $modalidad,
                    'sender_name' => 'Ana', 'sender_phone' => '7', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '7', 'recipient_address' => 'y',
                    'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => array_fill(0, $piezas, ['peso_kg' => 2, 'tipo_envio' => 'CAJA_TERRESTRE'])]);
                DB::table('guia')->where('id', $g->id)->update(['importe_total' => 50]);
                Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $r->id, 'orden' => $orden, 'user_id' => $r->user_id, 'estado' => 'ASIGNADA', 'punto' => [-63.18, -17.78]]);

                return ['id' => $g->id, 'p' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get(['id', 'codigo'])->toArray()];
            };

            return ['scz' => $scz->id, 'juan' => $rJuan->id, 'luis' => $rLuis->id,
                'a' => $guia('Uno', 2, $rJuan, 1, 'COLLECT'), 'b' => $guia('Dos', 1, $rJuan, 2), 'c' => $guia('Tres', 1, $rLuis, 1)];
        });
        tenancy()->end();
        [$a1, $a2] = $f['a']['p'];
        $b1 = $f['b']['p'][0];
        $c1 = $f['c']['p'][0];
        $td = $this->token('desp@md.test');
        $l = "{$this->base}/log";

        // LOG-18 (la noche anterior): las rutas de mañana, el armado pieza por pieza y "Marcar listo".
        $this->como($td)->getJson("{$l}/minidespachos?sucursal_id={$f['scz']}")->assertOk()->assertJsonPath('meta.fecha', '2026-12-02')
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.minidespacho', null)->assertJsonPath('data.0.piezas_ruta', 3);
        $md = $this->como($td)->postJson("{$l}/minidespachos", ['ruta_id' => $f['juan']])->assertCreated()->assertJsonPath('data.estado', 'EN_PREPARACION')
            ->assertJsonCount(3, 'data.pendientes')->json('data.id');
        $this->como($td)->postJson("{$l}/minidespachos", ['ruta_id' => $f['juan']])->assertCreated()->assertJsonPath('data.id', $md);
        $armar = fn ($codigo) => $this->como($td)->postJson("{$l}/minidespachos/{$md}/lecturas", ['codigo' => $codigo]);
        $armar($a1['codigo'])->assertOk()->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.ubicacion_sugerida', 'R-01');
        $armar($a1['codigo'])->assertJsonPath('data.resultado', 'DUPLICADA');
        $armar($c1['codigo'])->assertJsonPath('data.resultado', 'AJENA')->assertJsonPath('data.mensaje', 'Va al minidespacho de Luis.');
        $armar('NADA')->assertJsonPath('data.resultado', 'DESCONOCIDA');
        $armar($b1['codigo'])->assertJsonPath('data.minidespacho.piezas', 2);
        $this->como($td)->postJson("{$l}/minidespachos/{$md}/quitar", ['pieza_id' => $b1['id']])->assertOk()->assertJsonCount(2, 'data.pendientes');
        $armar($a2['codigo']);
        $armar($b1['codigo'])->assertJsonPath('data.minidespacho.piezas', 3)->assertJsonPath('data.minidespacho.peso_kg', 6)->assertJsonCount(0, 'data.minidespacho.pendientes');
        $this->como($td)->postJson("{$l}/minidespachos/{$md}/listo")->assertOk()->assertJsonPath('data.estado', 'LISTO');
        $this->como($td)->get("{$l}/minidespachos/{$md}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // MSG-05 (al día siguiente): Juan recibe en forma aleatoria; falta una de la muestra → pasa a física.
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00'));
        $this->tenant->run(function () use ($f, $juan, $luis) {
            foreach ([[$juan, $f['juan']], [$luis, $f['luis']]] as [$u, $r]) {
                $j = Jornada::create(['user_id' => $u, 'sucursal_id' => $f['scz'], 'fecha' => '2026-12-02', 'inicio' => now(), 'estado' => 'ABIERTA']);
                Ruta::whereKey($r)->update(['jornada_id' => $j->id]);
            }
        });
        tenancy()->end();
        $tj = $this->token('juan@md.test');
        $m = "{$this->base}/mensajero/carga";
        $this->como($tj)->getJson($m)->assertOk()->assertJsonPath('data.estado', 'LISTO')->assertJsonPath('data.esperadas', 3)->assertJsonPath('data.paradas', 2)
            ->assertJsonPath('data.por_tipo.CAJA_TERRESTRE', 3)->assertJsonPath('data.monto_a_cobrar', 50)->assertJsonPath('data.numero', fn ($n) => str_starts_with($n, '2026-'));
        $this->como($tj)->postJson("{$m}/muestra", ['porcentaje' => 34])->assertOk()->assertJsonPath('data.mensaje', 'Lee 2 de 3 elegidas al azar')->assertJsonCount(2, 'data.muestra');
        $this->como($tj)->postJson("{$m}/salir")->assertUnprocessable()->assertJsonPath('codigo', 'PASAR_A_FISICA');
        $this->como($tj)->getJson($m)->assertJsonPath('data.modo', 'FISICA');
        foreach ([$a1, $a2] as $p) {
            $this->como($tj)->postJson("{$m}/lecturas", ['codigo' => $p['codigo']])->assertJsonPath('data.resultado', 'OK');
        }
        $this->como($tj)->postJson("{$m}/lecturas", ['codigo' => $c1['codigo']])->assertJsonPath('data.mensaje', 'No es de tu minidespacho');
        $this->como($tj)->postJson("{$m}/salir", ['faltantes' => [['pieza_id' => $b1['id'], 'motivo' => 'MANANA']]])->assertOk()
            ->assertJsonPath('data.estado', 'CON_DIFERENCIAS')->assertJsonPath('data.salio_en', fn ($s) => $s !== null);

        // Luis: la oficina no armó el suyo; lo recibe en forma teórica ("Recibir todo") y sale.
        $tl = $this->token('luis@md.test');
        $this->como($tl)->postJson("{$m}/recibir-todo")->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')->assertJsonPath('data.modo', 'TEORICA')
            ->assertJsonPath('data.texto', '1 de 1 piezas cargadas');
        $this->como($tl)->postJson("{$m}/lecturas", ['codigo' => $c1['codigo']])->assertUnprocessable()->assertJsonValidationErrors('minidespacho');
        $this->como($tl)->postJson("{$m}/salir")->assertOk();
        $this->tenant->run(function () use ($a1, $c1, $f) {
            $this->assertSame(['RUT', 'RUT'], [Pieza::find($a1['id'])->estado, Pieza::find($c1['id'])->estado]);
            $this->assertSame('POSPUESTA', Tarea::where('guia_id', $f['b']['id'])->value('observaciones'));
        });
        tenancy()->end();
        $this->como($td)->getJson("{$l}/minidespachos?sucursal_id={$f['scz']}&fecha=2026-12-02")
            ->assertJsonPath('data.0.minidespacho.recepcion.modo', 'FISICA')->assertJsonPath('data.0.minidespacho.recepcion.faltantes', 1)
            ->assertJsonPath('data.1.minidespacho.recepcion.modo', 'TEORICA');

        // MSG-16: Juan no entregó la guía Uno; la descarga con una observación y cierra la jornada.
        $this->tenant->run(function () use ($f) {
            DB::table('pieza')->where('guia_id', $f['a']['id'])->update(['estado' => 'NEN']);
            DB::table('guia')->where('id', $f['a']['id'])->update(['estado' => 'NEN', 'numero' => 12346]);
            Tarea::where('guia_id', $f['a']['id'])->update(['estado' => 'FALLIDA']);
        });
        tenancy()->end();
        $cie = "{$this->base}/mensajero/cierre";
        $this->como($tj)->postJson("{$cie}/descarga", ['codigo' => $a1['codigo'], 'observacion' => 'Caja golpeada'])->assertOk()->assertJsonPath('data.descarga.texto', '1 de 2');
        $this->como($tj)->postJson("{$cie}/cerrar", ['km_fin' => 10, 'importe_entregado' => 0, 'faltantes' => [['pieza_id' => $a2['id'], 'motivo' => 'Sin etiqueta: la traigo en la mano']]])->assertOk();

        // LOG-19: por recibir, resumen, "Escribir número" para la que no se escanea, lectura física y cierre.
        $d = $this->como($td)->getJson("{$l}/descargas?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.estado', 'LISTO')
            ->assertJsonPath('data.0.resumen.devueltas', 1)->assertJsonPath('data.0.resumen.observadas', 1)->assertJsonPath('data.0.resumen.efectivo_declarado', 0)->json('data.0.id');
        $this->como($td)->getJson("{$l}/descargas/{$d}/buscar?digitos=34")->assertUnprocessable()->assertJsonValidationErrors('digitos');
        $this->como($td)->getJson("{$l}/descargas/{$d}/buscar?digitos=346")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.guia', 12346)
            ->assertJsonPath('data.0.destinatario', 'Uno');
        $this->como($td)->postJson("{$l}/descargas/{$d}/lecturas", ['codigo' => $a1['codigo']])->assertOk()->assertJsonPath('data.resultado', 'OK');
        $this->como($td)->postJson("{$l}/descargas/{$d}/lecturas", ['codigo' => $a1['codigo']])->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($td)->postJson("{$l}/descargas/{$d}/lecturas", ['pieza_id' => $a2['id']])->assertJsonPath('data.resultado', 'OK')
            ->assertJsonPath('data.minidespacho.piezas', 2);
        $this->como($td)->postJson("{$l}/descargas/{$d}/lecturas", ['codigo' => $c1['codigo']])->assertJsonPath('data.resultado', 'AJENA');
        $this->como($td)->postJson("{$l}/descargas/{$d}/observar", ['pieza_id' => $a2['id'], 'observacion' => 'Sin sticker'])->assertOk();
        $this->como($td)->postJson("{$l}/descargas/{$d}/cerrar")->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')->assertJsonPath('data.resumen.observadas', 2);
        $this->como($td)->postJson("{$l}/descargas/{$d}/recibir-todo")->assertUnprocessable();
        $this->assertSame(['ALO', 'ALO'], $this->tenant->run(fn () => [Pieza::find($a1['id'])->estado, Pieza::find($a2['id'])->estado]));
        tenancy()->end();

        // El mensajero no entra a la consola.
        $this->como($tj)->getJson("{$l}/descargas?sucursal_id={$f['scz']}")->assertForbidden();
    }
}
