<?php

namespace Tests\Feature\StageMessenger;

use App\Jobs\EnviarSms;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Jornada;
use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * StageMESSENGER · MSG-13 Guía asistida (flujo S): doña Carmen pide por teléfono enviar una caja a su
 * hijo; la central registra el recojo con el chip "Guía asistida"; el mensajero la busca por carnet,
 * completa la guía, le muestra el precio, ella firma, cobra en efectivo y Carmen recibe el aviso por
 * SMS. Otra persona en la calle: alta en el momento, por cobrar al destinatario, aviso por WhatsApp.
 */
class GuiaAsistidaTest extends StageAdminTestCase
{
    public function test_recojo_asistido_desde_la_central_y_guia_en_la_calle(): void
    {
        Storage::fake('local');
        Bus::fake([EnviarSms::class]);
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-msg-guia-asistida');
        $juan = $this->usuario('juan@asistida.test', 'mensajero');
        $this->usuario('central@asistida.test', 'operador');
        $f = $this->tenant->run(function () use ($juan) {
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $cbb = Ciudad::where('codigo', 'CBB')->first();
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            Branch::create(['abreviatura' => 'CBB', 'name' => 'Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $cbb->id, 'address' => 'Av. Ayacucho 1']);
            $s = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5, 'horas_compromiso' => 24]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $lpb->id, 'ciudad_destino_id' => $cbb->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
            Jornada::create(['user_id' => $juan, 'sucursal_id' => $lpz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);

            return ['lpz' => $lpz->id, 'lpb' => $lpb->id, 'cbb' => $cbb->id, 'servicio' => $s->id];
        });
        tenancy()->end();
        $central = $this->token('central@asistida.test');
        $t = $this->token('juan@asistida.test');

        // La central registra el recojo pedido por teléfono (remitente nuevo, alta con nombre y celular).
        $recojo = $this->como($central)->postJson("{$this->base}/log/recojos", [
            'sucursal_id' => $f['lpz'], 'remitente' => ['documento' => '1234567', 'nombre' => 'Carmen Vargas', 'celular' => '71234567'],
            'direccion' => ['ciudad_id' => $f['lpb'], 'calle' => 'Calle Pichincha 455', 'referencia' => 'Puerta verde', 'lat' => -16.5, 'lng' => -68.13],
            'fecha' => '2026-12-01', 'desde' => '15:00', 'hasta' => '18:00', 'observaciones' => 'Quiere enviar una caja a su hijo',
        ])->assertCreated()->assertJsonPath('data.guia_asistida', true)->assertJsonPath('data.origen', 'CALLCENTER')->json('data');
        $this->como($central)->postJson("{$this->base}/log/recojos/{$recojo['id']}/asignar", ['user_id' => $juan])->assertOk();
        $tarea = $this->como($t)->getJson("{$this->base}/mensajero/hoy")->assertOk()
            ->assertJsonPath('data.recojos.0.chips.0.tipo', 'GUIA_ASISTIDA')->json('data.recojos.0.tarea_id');

        // Paso 1: la busca por carnet.
        $ga = "{$this->base}/mensajero/guia-asistida";
        // Catálogos para el formulario (la app los guarda para abrirlo sin señal).
        $this->como($t)->getJson("{$ga}/opciones")->assertOk()->assertJsonStructure(['data' => ['ciudades', 'servicios', 'tipos_envio', 'numeracion']]);
        $carmen = $this->como($t)->getJson("{$ga}/remitente?documento=1234567")->assertOk()->assertJsonPath('data.encontrado', true)
            ->assertJsonPath('data.cliente.nombre', 'Carmen Vargas')->json('data.cliente.id');
        $envio = fn (array $extra = []) => [
            'tarea_id' => $tarea, 'cliente_id' => $carmen, 'servicio_id' => $f['servicio'], 'ciudad_destino_id' => $f['cbb'],
            'destinatario' => ['nombre' => 'Mario Vargas', 'celular' => '76543210', 'direccion' => 'Av. Heroínas 120'],
            'piezas' => [['peso_kg' => 4, 'tipo_envio' => 'CAJA_TERRESTRE']], 'modalidad_pago' => 'PREPAGO', ...$extra,
        ];
        // Paso 4: "Muéstrale esto al cliente".
        $this->como($t)->postJson("{$ga}/cotizacion", $envio())->assertOk()->assertJsonPath('data.destino', 'Cochabamba')
            ->assertJsonPath('data.servicio', 'Estándar')->assertJsonPath('data.total', 40)->assertJsonPath('data.fecha_estimada', '2026-12-02')
            ->assertJsonPath('data.texto_conformidad', 'Estoy de acuerdo con los datos y el precio');
        // Sin firma no se registra; con firma y efectivo, sí.
        $this->como($t)->post($ga, $envio(['aviso_remitente' => 'SMS', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50]]),
            ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('firma');
        $r = $this->como($t)->post($ga, $envio(['aviso_remitente' => 'SMS', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50],
            'firma' => UploadedFile::fake()->image('firma.png')]), ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.guia.estado', 'REC')->assertJsonPath('data.cobro.cambio', 10)
            ->assertJsonPath('data.aviso_remitente', 'SMS')->assertJsonPath('data.guia.piezas_detalle.0.nro', 1)->json('data');
        $this->como($t)->get($r['etiqueta_zpl_url'])->assertOk();
        $this->tenant->run(function () use ($r) {
            $g = Guia::find($r['guia']['id']);
            $this->assertTrue($g->asistida);
            $this->assertNotNull($g->firma_conformidad_url);
            $this->assertSame(40.0, (float) Pago::where('guia_id', $g->id)->where('medio', 'EFECTIVO')->value('importe'));
            $sms = Notificacion::where('guia_id', $g->id)->where('canal', 'SMS')->first();
            $this->assertSame('71234567', $sms->destino);
            $this->assertStringContainsString("guía {$g->numero}", $sms->contenido);
            $this->assertStringContainsString('Total Bs 40,00', $sms->contenido);
        });
        tenancy()->end();
        Bus::assertDispatched(EnviarSms::class);
        // El recojo se completa con la guía asistida.
        $this->como($t)->postJson("{$this->base}/mensajero/tareas/{$tarea}/recojo/completar", ['guias' => [$r['guia']['id']]],
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.recojo_estado', 'RECOGIDA');

        // En la calle (sin recojo): alta en el momento, por cobrar al destinatario y aviso por WhatsApp.
        $this->como($t)->postJson("{$ga}/remitente", ['documento' => '7654321'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('nombre');
        $pedro = $this->como($t)->postJson("{$ga}/remitente", ['documento' => '7654321', 'nombre' => 'Pedro Lima', 'celular' => '70011122'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.nuevo', true)->json('data.id');
        $this->como($t)->post($ga, [...$envio(['cliente_id' => $pedro, 'modalidad_pago' => 'COLLECT', 'aviso_remitente' => 'WHATSAPP',
            'firma' => UploadedFile::fake()->image('firma.png')]), 'tarea_id' => null], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.cobro', null)->assertJsonPath('data.guia.modalidad_pago', 'COLLECT');
        // Contado sin medio de pago: no.
        $this->como($t)->post($ga, [...$envio(['aviso_remitente' => 'SMS', 'firma' => UploadedFile::fake()->image('firma.png')]), 'tarea_id' => null],
            ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('cobro.medio');
    }

    /**
     * El mensajero hace la guía desde el atajo del tablero (sin `tarea_id`) en vez de desde el recojo:
     * si tiene abierto un recojo "Guía asistida" de ese cliente, la guía queda en ese recojo; la de
     * otro cliente, no.
     */
    public function test_guia_sin_tarea_se_liga_al_recojo_asistido_del_mismo_cliente(): void
    {
        Storage::fake('local');
        Bus::fake([EnviarSms::class]);
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-msg-asistida-liga');
        $juan = $this->usuario('juan@liga.test', 'mensajero');
        $this->usuario('central@liga.test', 'operador');
        $f = $this->tenant->run(function () use ($juan) {
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $cbb = Ciudad::where('codigo', 'CBB')->first();
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            Branch::create(['abreviatura' => 'CBB', 'name' => 'Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $cbb->id, 'address' => 'Av. Ayacucho 1']);
            $s = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5, 'horas_compromiso' => 24]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $lpb->id, 'ciudad_destino_id' => $cbb->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
            Jornada::create(['user_id' => $juan, 'sucursal_id' => $lpz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);

            return ['lpz' => $lpz->id, 'lpb' => $lpb->id, 'cbb' => $cbb->id, 'servicio' => $s->id];
        });
        tenancy()->end();
        $central = $this->token('central@liga.test');
        $t = $this->token('juan@liga.test');

        $recojo = $this->como($central)->postJson("{$this->base}/log/recojos", [
            'sucursal_id' => $f['lpz'], 'remitente' => ['documento' => '1234567', 'nombre' => 'Carmen Vargas', 'celular' => '71234567'],
            'direccion' => ['ciudad_id' => $f['lpb'], 'calle' => 'Calle Pichincha 455', 'lat' => -16.5, 'lng' => -68.13],
            'fecha' => '2026-12-01', 'desde' => '15:00', 'hasta' => '18:00',
        ])->assertCreated()->assertJsonPath('data.guia_asistida', true)->json('data');
        $this->como($central)->postJson("{$this->base}/log/recojos/{$recojo['id']}/asignar", ['user_id' => $juan])->assertOk();

        $ga = "{$this->base}/mensajero/guia-asistida";
        $carmen = $this->como($t)->getJson("{$ga}/remitente?documento=1234567")->assertOk()->json('data.cliente.id');
        $pedro = $this->como($t)->postJson("{$ga}/remitente", ['documento' => '7654321', 'nombre' => 'Pedro Lima', 'celular' => '70011122'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $guia = fn (int $cliente) => $this->como($t)->post($ga, [
            'cliente_id' => $cliente, 'servicio_id' => $f['servicio'], 'ciudad_destino_id' => $f['cbb'],
            'destinatario' => ['nombre' => 'Mario Vargas', 'celular' => '76543210', 'direccion' => 'Av. Heroínas 120'],
            'piezas' => [['peso_kg' => 4]], 'modalidad_pago' => 'COLLECT', 'aviso_remitente' => 'SMS',
            'firma' => UploadedFile::fake()->image('firma.png'),
        ], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.guia.id');

        $deCarmen = $guia($carmen);
        $dePedro = $guia($pedro);

        $this->tenant->run(function () use ($recojo, $deCarmen, $dePedro) {
            $ligadas = DB::table('solicitud_recojo_guia')->where('solicitud_id', $recojo['id'])->pluck('guia_id')->all();
            $this->assertSame([$deCarmen], $ligadas);
            $this->assertFalse(DB::table('solicitud_recojo_guia')->where('guia_id', $dePedro)->exists());
        });
        tenancy()->end();

        // Y el recojo se puede completar con ella.
        $tarea = $this->como($t)->getJson("{$this->base}/mensajero/hoy")->assertOk()->json('data.recojos.0.tarea_id');
        $this->como($t)->postJson("{$this->base}/mensajero/tareas/{$tarea}/recojo/completar", ['guias' => [$deCarmen]],
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.recojo_estado', 'RECOGIDA');
    }
}
