<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\User;
use App\Support\Etiquetas\Stickers;
use App\Support\Log\RecojosLog;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Contingencia de etiquetas (flujo T de la especificación): ADM-27 stickers prenumerados, MSG-22 sin
 * impresora (sticker del kit y número a mano), LOG-22 regularización y ADM-28 activos.
 */
class ContingenciaEtiquetasTest extends StageAdminTestCase
{
    public function test_stickers_sin_impresora_regularizacion_y_activos(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 15:00:00'));
        $this->empresa('test-adm-etiquetas');
        $this->usuario('admin@etq.test');
        $moto = $this->usuario('juan@etq.test', 'mensajero');
        $otro = $this->usuario('luis@etq.test', 'mensajero');
        $desp = $this->usuario('desp@etq.test', 'despachador');
        $f = $this->tenant->run(function () use ($moto, $otro, $desp) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => Ciudad::where('codigo', 'LPB')->value('id'), 'address' => 'y']);
            foreach ([$moto, $otro, $desp] as $u) {
                User::find($u)->sucursales()->sync([$scz->id]);
            }
            Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $servicio = Servicio::create(['codigo' => 'EST', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'celular' => '70011122']);
            $d = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Av. 6 de Agosto', 'numero' => '2100', 'punto' => [-63.19, -17.79]]);
            $s = SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $d->id, 'sucursal_id' => $scz->id, 'ventana_desde' => '2026-12-01 16:00:00', 'ventana_hasta' => '2026-12-01 17:00:00']);
            app(RecojosLog::class)->asignar($s, User::find($moto), User::find($moto));
            $guia = fn (int $piezas) => app(CreateGuiaAction::class)->handle(['canal' => 'WEB', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'servicio_id' => $servicio->id,
                'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'x', 'recipient_name' => 'Ana', 'recipient_phone' => '71111111',
                'recipient_address' => 'Calle 1', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'modalidad_pago' => 'CREDITO',
                'piezas' => array_fill(0, $piezas, ['peso_kg' => 2])]);
            $g = $guia(2);
            DB::table('solicitud_recojo_guia')->insert(['solicitud_id' => $s->id, 'guia_id' => $g->id]);
            $ajena = $guia(1);

            return ['scz' => $scz->id, 'lpz' => $lpz->id, 'guia' => $g->numero, 'digito' => $g->digito_verif,
                'piezas' => Pieza::where('guia_id', $g->id)->orderBy('nro_pieza')->get(['id', 'codigo'])->toArray(),
                'ajena' => Pieza::where('guia_id', $ajena->id)->value('id'),
                'codigos' => collect([1, 2, 5, 150, 201, 251])->mapWithKeys(fn ($s) => [$s => Stickers::codigo($s)])->all()];
        });
        tenancy()->end();
        $t = $this->token('admin@etq.test');
        $a = "{$this->base}/admin";

        // ADM-27: pedido de 250 stickers 10×10 (rollos de 100) → archivo, vista previa, imprenta, recepción.
        $this->como($t)->getJson("{$a}/stickers/lotes/propuesta?cantidad=250")->assertOk()->assertJsonPath('data.serie_desde', 1)->assertJsonPath('data.serie_hasta', 250);
        $lote = $this->como($t)->postJson("{$a}/stickers/lotes", ['formato' => '10X10', 'cantidad' => 250, 'por_rollo' => 100, 'proveedor' => 'Imprenta Illimani', 'costo_total' => 375])
            ->assertCreated()->assertJsonPath('data.numero', 1)->assertJsonPath('data.estado', 'BORRADOR')->assertJsonPath('data.primer_codigo', $f['codigos'][1])->json('data.id');
        $this->como($t)->getJson("{$a}/stickers/lotes/propuesta?cantidad=500")->assertJsonPath('data.serie_desde', 251)->assertJsonPath('data.primer_codigo', $f['codigos'][251]);
        $this->como($t)->get("{$a}/stickers/lotes/{$lote}/archivo")->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->como($t)->get("{$a}/stickers/lotes/{$lote}/vista-previa")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->postJson("{$a}/stickers/lotes/{$lote}/recibir")->assertOk()->assertJsonPath('data.rollos.total', 3)->assertJsonPath('data.rollos.en_almacen', 3);
        $this->como($t)->postJson("{$a}/stickers/lotes/{$lote}/recibir")->assertUnprocessable();
        $this->como($t)->postJson("{$a}/stickers/lotes/{$lote}/enviar")->assertUnprocessable();
        $this->como($t)->get("{$a}/stickers/lotes/{$lote}/nucleos")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $rollos = collect($this->como($t)->getJson("{$a}/stickers/rollos?lote_id={$lote}")->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.total', 50)->json('data'))->keyBy('codigo');
        $this->como($t)->postJson("{$a}/stickers/rollos/{$rollos['L0001-R001']['id']}/asignar", ['user_id' => $moto])->assertOk()->assertJsonPath('data.asignado_a.nombre', 'Juan');
        $this->como($t)->getJson("{$a}/stickers/consumo")->assertOk()->assertJsonPath('data.rollos_en_almacen', 2)
            ->assertJsonPath('data.alerta', 'Quedan 2 rollos en almacén: haz un pedido nuevo.');
        // Un segundo pedido anulado no ocupa la serie.
        $lote2 = $this->como($t)->postJson("{$a}/stickers/lotes", ['formato' => '10X5', 'cantidad' => 100, 'por_rollo' => 50])->assertCreated()->assertJsonPath('data.serie_desde', 251)->json('data.id');
        $this->como($t)->postJson("{$a}/stickers/lotes/{$lote2}/enviar")->assertOk()->assertJsonPath('data.estado', 'EN_IMPRENTA');
        $this->como($t)->postJson("{$a}/stickers/lotes/{$lote2}/anular", ['motivo' => 'Formato equivocado'])->assertOk()->assertJsonPath('data.estado', 'ANULADO');
        $this->como($t)->getJson("{$a}/stickers/lotes/propuesta?cantidad=10")->assertJsonPath('data.serie_desde', 251);

        // ADM-28: impresora asignada a Juan y una de repuesto en Santa Cruz.
        $imp = $this->como($t)->postJson("{$a}/activos", ['tipo' => 'IMPRESORA', 'marca' => 'Zebra', 'modelo' => 'ZQ220', 'serie' => 'XXZQ220-00123', 'sucursal_id' => $f['scz']])
            ->assertCreated()->assertJsonPath('data.estado', 'DISPONIBLE')->json('data.id');
        $this->como($t)->postJson("{$a}/activos", ['tipo' => 'IMPRESORA', 'serie' => 'XXZQ220-00123'])->assertUnprocessable()->assertJsonValidationErrors('serie');
        $rep = $this->como($t)->postJson("{$a}/activos", ['tipo' => 'IMPRESORA', 'marca' => 'Zebra', 'serie' => 'XXZQ220-00999', 'sucursal_id' => $f['scz'], 'es_repuesto' => true])->assertCreated()->json('data.id');
        $this->como($t)->postJson("{$a}/activos/{$imp}/asignar", ['user_id' => $moto])->assertOk()->assertJsonPath('data.estado', 'ASIGNADO');
        $this->como($t)->postJson("{$a}/activos/{$imp}/asignar", ['user_id' => $otro])->assertUnprocessable();

        // MSG-22: Juan pierde la impresora → se registra en el activo y pide una de repuesto con su ubicación.
        $tm = $this->token('juan@etq.test');
        $m = "{$this->base}/mensajero";
        $this->como($tm)->getJson("{$m}/sin-impresora")->assertOk()->assertJsonPath('data.rollos.0.codigo', 'L0001-R001')->assertJsonPath('data.rollos.0.disponibles', 100)
            ->assertJsonPath('data.impresora.serie', 'XXZQ220-00123')->assertJsonCount(4, 'data.motivos');
        $this->como($tm)->postJson("{$m}/sin-impresora/reporte", ['motivo' => 'PERDIDA', 'solicitar_repuesto' => true, 'lat' => -17.79, 'lng' => -63.19])->assertCreated()
            ->assertJsonPath('data.impresora.estado', 'PERDIDO')->assertJsonPath('data.solicitud.ubicacion.lat', -17.79);

        // Opción 1: sticker del kit. Dígito mal, rollo que no es suyo, bien, repetido; y una pieza que no es de sus tareas.
        [$p1, $p2] = $f['piezas'];
        $mal = substr($f['codigos'][5], 0, -1).'0';
        $this->como($tm)->postJson("{$m}/piezas/{$p1['id']}/sticker", ['codigo' => $mal])->assertUnprocessable()->assertJsonPath('errors.codigo.0', 'Código no válido: revisa el dígito.');
        $this->como($tm)->postJson("{$m}/piezas/{$p1['id']}/sticker", ['codigo' => $f['codigos'][150]])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'Ese rollo no está asignado a ti (L0001-R002).');
        $this->como($tm)->postJson("{$m}/piezas/{$p1['id']}/sticker", ['codigo' => strtolower($f['codigos'][5])])->assertCreated()
            ->assertJsonPath('data.mensaje', "Sticker {$f['codigos'][5]} vinculado a la pieza 1/2")->assertJsonPath('data.siguiente.codigo', $p2['codigo']);
        $this->como($tm)->postJson("{$m}/piezas/{$p2['id']}/sticker", ['codigo' => $f['codigos'][5]])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', "Ese sticker ya se usó en la pieza {$p1['codigo']}.");
        $this->como($tm)->postJson("{$m}/piezas/{$f['ajena']}/sticker", ['codigo' => $f['codigos'][2]])->assertNotFound()->assertJsonPath('codigo', 'NO_ES_TUYA');
        // El sticker del kit se lee como la pieza.
        $this->assertSame($p1['id'], $this->tenant->run(fn () => Pieza::leida($f['codigos'][5])->value('id')));
        tenancy()->end();

        // Opción 2: número a mano con foto obligatoria.
        $texto = "{$f['guia']}-{$f['digito']} · 2/2";
        $this->como($tm)->getJson("{$m}/piezas/{$p2['id']}/numero-a-mano")->assertOk()->assertJsonPath('data.texto', $texto);
        $this->como($tm)->postJson("{$m}/piezas/{$p2['id']}/numero-a-mano", ['motivo' => 'SIN_KIT'])->assertUnprocessable()->assertJsonValidationErrors('foto');
        $this->como($tm)->post("{$m}/piezas/{$p2['id']}/numero-a-mano", ['motivo' => 'SIN_KIT', 'foto' => UploadedFile::fake()->image('caja.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.texto', $texto)->assertJsonPath('data.etiqueta', 'MANUAL');
        $this->como($tm)->post("{$m}/piezas/{$p1['id']}/numero-a-mano", ['motivo' => 'SIN_KIT', 'foto' => UploadedFile::fake()->image('caja.jpg')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('pieza');

        // No se consolida con el número a mano (la base también lo frena).
        $this->tenant->run(function () use ($p2, $f) {
            $c = DB::table('contenedor')->insertGetId(['codigo' => 'SCB-S-000001', 'tipo' => 'SACA', 'sucursal_origen_id' => $f['scz'], 'sucursal_destino_id' => $f['lpz'], 'estado' => 'ABIERTO']);
            try {
                DB::table('contenedor_pieza')->insert(['contenedor_id' => $c, 'pieza_id' => $p2['id']]);
                $this->fail('Debió rechazar la pieza con número a mano.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('tiene el número escrito a mano', $e->getMessage());
            }
        });
        tenancy()->end();

        // LOG-22: bandeja (rojo pasadas 2 horas), foto, sticker ZPL, confirmar con el código correcto.
        $td = $this->token('desp@etq.test');
        $l = "{$this->base}/log/etiquetas-manuales";
        $this->travel(3)->hours();
        $em = $this->como($td)->getJson("{$l}?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero_escrito', $texto)
            ->assertJsonPath('data.0.demorada', true)->assertJsonPath('data.0.mensajero', 'Juan')->assertJsonPath('meta.pendientes', 1)->json('data.0.id');
        $this->como($td)->get("{$l}/{$em}/foto")->assertOk();
        $this->assertStringContainsString($p2['codigo'], $this->como($td)->get("{$l}/{$em}/sticker")->assertOk()->getContent());
        $this->como($td)->postJson("{$l}/{$em}/confirmar", ['codigo' => $p1['codigo']])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($td)->postJson("{$l}/{$em}/confirmar", ['codigo' => $p2['codigo']])->assertOk()->assertJsonPath('data.forma', 'IMPRESA');
        $this->como($td)->getJson("{$l}?sucursal_id={$f['scz']}")->assertJsonCount(0, 'data');
        $this->assertSame('IMPRESA', $this->tenant->run(fn () => Pieza::find($p2['id'])->etiqueta_estado));
        tenancy()->end();

        // ADM-28: indicador del mes y el pedido de repuesto atendido al asignarle la de reserva.
        $this->como($t)->getJson("{$a}/activos/indicador?mes=2026-12")->assertOk()->assertJsonPath('data.por_mensajero.0.nombre', 'Juan')
            ->assertJsonPath('data.por_mensajero.0.etiquetas_a_mano', 1)->assertJsonPath('data.por_mensajero.0.stickers_kit', 1)->assertJsonPath('data.por_mensajero.0.equipos_perdidos', 1)
            ->assertJsonPath('data.solicitudes_pendientes', 1)->assertJsonPath('data.repuestos_por_sucursal.1.sucursal', 'Santa Cruz')->assertJsonPath('data.repuestos_por_sucursal.1.alerta', false)
            ->assertJsonPath('data.repuestos_por_sucursal.0.alerta', true);
        $this->como($t)->getJson("{$a}/activos/solicitudes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.mensajero.nombre', 'Juan');
        $this->como($t)->postJson("{$a}/activos/{$rep}/asignar", ['user_id' => $moto, 'observacion' => 'Repuesto por pérdida'])->assertOk();
        $this->como($t)->getJson("{$a}/activos/solicitudes")->assertJsonCount(0, 'data');
        $this->como($t)->getJson("{$a}/activos/{$imp}")->assertOk()->assertJsonPath('data.estado', 'PERDIDO')
            ->assertJsonPath('data.historial.0.tipo', 'PERDIDA')->assertJsonPath('data.historial.1.tipo', 'ASIGNACION')->assertJsonPath('data.historial.2.tipo', 'ALTA');
        $this->como($t)->postJson("{$a}/activos/{$imp}/devolver", ['observacion' => 'Apareció'])->assertOk()->assertJsonPath('data.estado', 'DISPONIBLE');
        $this->como($t)->postJson("{$a}/activos/{$imp}/reparacion")->assertOk()->assertJsonPath('data.estado', 'EN_REPARACION');
        $this->como($t)->postJson("{$a}/activos/{$imp}/baja", ['observacion' => 'Sin arreglo'])->assertOk()->assertJsonPath('data.estado', 'BAJA');
        $this->como($t)->getJson("{$a}/activos?estado=ASIGNADO")->assertJsonCount(1, 'data')->assertJsonPath('data.0.asignado_a.nombre', 'Juan');

        // Rollos: devolver y perdido (ya no se usan).
        $this->como($t)->postJson("{$a}/stickers/rollos/{$rollos['L0001-R001']['id']}/devolver")->assertOk()->assertJsonPath('data.estado', 'EN_ALMACEN')->assertJsonPath('data.usados', 1);
        $this->como($t)->postJson("{$a}/stickers/rollos/{$rollos['L0001-R003']['id']}/perdido", ['observacion' => 'Se mojó'])->assertOk()->assertJsonPath('data.disponibles', 0);
        $this->como($t)->postJson("{$a}/stickers/rollos/{$rollos['L0001-R003']['id']}/asignar", ['user_id' => $moto])->assertUnprocessable();
        $this->como($t)->getJson("{$a}/stickers/lotes/{$lote}")->assertOk()->assertJsonPath('data.usados', 1)->assertJsonPath('data.disponibles', 249)->assertJsonPath('data.rollos.perdidos', 1);

        // Permisos: el mensajero no administra stickers ni activos; el despachador no entra a ADM-27.
        $this->como($tm)->getJson("{$a}/stickers/lotes")->assertForbidden();
        $this->como($td)->getJson("{$a}/activos")->assertForbidden();
    }
}
