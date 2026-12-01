<?php

namespace Tests\Feature\StageBox;

use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\PlantillaNotificacion;
use App\Models\Prealerta;
use App\Support\Box\Casilleros;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageBOX · bloque 2: recepción en Miami (con y sin prealerta) y paquetes sin identificar. */
class RecepcionTest extends StageAdminTestCase
{
    public function test_recepcion_en_miami_y_sin_identificar(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-recepcion');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $f = $this->tenant->run(function () {
            $mia = Ciudad::where('codigo', 'MIA')->first();
            $cbb = Ciudad::where('codigo', 'CBB')->first();
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $mia->id, 'address' => '8400 NW 25th St, Doral, FL', 'tipo' => 'WAREHOUSE']);
            $ofi = Branch::create(['abreviatura' => 'CBB', 'name' => 'Oficina Cochabamba', 'city' => $cbb->nombre, 'ciudad_id' => $cbb->id, 'address' => 'Av. Heroínas', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami estándar', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ximena Paz', 'nro_documento' => '4455667', 'celular' => '70011122', 'canal_alta' => 'ADMIN']);
            $c = app(Casilleros::class)->abrir($cliente, $ofi->id);
            $pre = Prealerta::create(['casillero_id' => $c->id, 'tienda' => 'Amazon', 'tracking' => '1Z999AA10123456784', 'contenido' => 'Tablet Samsung Galaxy Tab A9',
                'valor_usd' => 179.99, 'categoria' => 'ELECTRONICO']);
            $juan = app(Casilleros::class)->abrir(Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Juan Pérez', 'nro_documento' => '9988776',
                'celular' => '70099988', 'canal_alta' => 'ADMIN']), $ofi->id);
            PlantillaNotificacion::create(['evento' => 'BOX_RECIBIDO', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'box_recibido', 'idioma' => 'es',
                'cuerpo' => 'Hola {nombre}, tu paquete llegó a Miami: {detalle}.', 'estado_meta' => 'APROBADA', 'activa' => true]);

            return ['wh' => $wh->id, 'ofi' => $ofi->id, 'casillero' => $c->codigo, 'prealerta' => $pre->id, 'juan' => $juan->codigo, 'juan_id' => $juan->id];
        });
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";
        $fotos = fn () => ['foto_paquete' => UploadedFile::fake()->image('paquete.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('etiqueta.jpg')];
        $recibir = fn (array $d) => $this->como($t)->post("{$b}/recepcion", $d, ['Accept' => 'application/json']);

        // Escanear el tracking: prealerta encontrada.
        $this->como($t)->getJson("{$b}/recepcion/buscar?q=1z999aa10123456784")->assertOk()->assertJsonPath('data.encontrado', 'PREALERTA')
            ->assertJsonPath('data.casillero.codigo', $f['casillero'])->assertJsonPath('data.prealerta.tienda', 'Amazon');
        $paquete = ['sucursal_id' => $f['wh'], 'tracking' => '1Z999AA10123456784', 'peso_kg' => 0.8, 'largo_cm' => 30, 'ancho_cm' => 25, 'alto_cm' => 10];
        $recibir($paquete)->assertUnprocessable()->assertJsonValidationErrors(['foto_paquete', 'foto_etiqueta']);
        $recibir(['sucursal_id' => $f['ofi']] + $paquete + $fotos())->assertUnprocessable()->assertJsonValidationErrors('sucursal_id');

        // Recibir: código UBB-B…, importe USD/Bs, guía BOX y WhatsApp.
        $p1 = $recibir($paquete + $fotos())->assertCreated()->assertJsonPath('data.identificado', true)->assertJsonPath('data.estado', 'EN_MIAMI')
            ->assertJsonPath('data.casillero', $f['casillero'])->assertJsonPath('data.peso_cobrable_kg', 1.5)->assertJsonPath('data.importe_usd', 45)
            ->assertJsonPath('data.importe_bs', 313.2)->assertJsonPath('data.categoria', 'ELECTRONICO')
            ->assertJsonPath('data.mensaje_cliente', 'Tu paquete de Amazon llegó a Miami: 1,5 kg · USD 45,00. Te avisaremos cuando salga hacia Bolivia.')->json('data');
        $this->assertMatchesRegularExpression('#^TES-B\d{8}-1/1$#', $p1['codigo']);
        $this->tenant->run(function () use ($p1, $f) {
            $g = Guia::find($p1['guia_id']);
            $this->assertSame(['BOX', 'ALO', 'COLLECT', $f['ofi'], 313.2], [$g->tipo, $g->estado, $g->modalidad_pago, $g->sucursal_destino_id, (float) $g->importe_total]);
            $this->assertSame($p1['codigo'], Pieza::where('guia_id', $g->id)->value('codigo'));
            $this->assertSame('RECIBIDA', Prealerta::find($f['prealerta'])->estado);
            $this->assertSame('Hola Ximena Paz, tu paquete llegó a Miami: Amazon · 1,5 kg · USD 45,00.', DB::table('notificacion')->where('evento', 'BOX_RECIBIDO')->value('contenido'));
        });
        tenancy()->end();
        $recibir($paquete + $fotos())->assertUnprocessable()->assertJsonPath('errors.tracking.0', "Ese tracking ya se recibió ({$p1['codigo']}).");
        $this->como($t)->getJson("{$b}/recepcion/buscar?q=1Z999AA10123456784")->assertJsonPath('data.encontrado', null)->assertJsonPath('data.ya_recibido', $p1['codigo']);
        $zpl = $this->como($t)->get("{$b}/recepcion/{$p1['id']}/sticker")->assertOk()->getContent();
        $this->assertStringContainsString("^BCN,200,Y,N,N^FD{$p1['codigo']}^FS", $zpl);

        // Sin prealerta, con el código BOX de la etiqueta: identificado igual.
        $recibir(['sucursal_id' => $f['wh'], 'tracking' => 'TBA325814701', 'casillero' => strtolower($f['casillero']), 'peso_kg' => 2.2] + $fotos())
            ->assertCreated()->assertJsonPath('data.identificado', true)->assertJsonPath('data.peso_cobrable_kg', 2.5)->assertJsonPath('data.importe_usd', 75);

        // Casillero suspendido: no se asigna; "Enviar a sin identificar".
        $this->tenant->run(fn () => DB::table('casillero')->where('id', $f['juan_id'])->update(['estado' => 'SUSPENDIDO']));
        tenancy()->end();
        $recibir(['sucursal_id' => $f['wh'], 'tracking' => 'SUSP-0001', 'casillero' => $f['juan'], 'peso_kg' => 1] + $fotos())->assertUnprocessable()
            ->assertJsonPath('codigo', 'CASILLERO_NO_ACTIVO');
        $recibir(['sucursal_id' => $f['wh'], 'tracking' => 'SUSP-0001', 'casillero' => $f['juan'], 'peso_kg' => 1, 'sin_identificar' => true] + $fotos())
            ->assertCreated()->assertJsonPath('data.estado', 'SIN_IDENTIFICAR');
        $this->tenant->run(fn () => DB::table('casillero')->where('id', $f['juan_id'])->update(['estado' => 'ACTIVO']));
        tenancy()->end();

        // Sin prealerta ni código: queda sin identificar; a los 7 días es urgente; se asigna, se avisa a posibles o se devuelve.
        $s1 = $recibir(['sucursal_id' => $f['wh'], 'tracking' => '940011189922385', 'etiqueta_nombre' => 'J. PEREZ', 'peso_kg' => 1.2] + $fotos())
            ->assertCreated()->assertJsonPath('data.identificado', false)->assertJsonPath('data.estado', 'SIN_IDENTIFICAR')->assertJsonPath('data.mensaje_cliente', null)->json('data');
        $s2 = $recibir(['sucursal_id' => $f['wh'], 'tracking' => 'SINDUENO0001', 'peso_kg' => 0.3] + $fotos())->assertCreated()->json('data');
        $si = "{$b}/sin-identificar";
        $this->como($t)->getJson("{$si}?sucursal_id={$f['wh']}")->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.1.urgente', false)
            ->assertJsonPath('data.1.etiqueta_nombre', 'J. PEREZ');
        $this->como($t)->getJson("{$si}/{$s1['id']}/posibles")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.casillero', $f['juan']);
        $this->como($t)->postJson("{$si}/{$s1['id']}/avisar", ['casilleros' => [$f['juan']]])->assertOk()->assertJsonPath('data.avisados', 1);
        $this->travel(7)->days();
        $t = $this->token('box@ubb.test');
        $this->como($t)->getJson("{$si}?sucursal_id={$f['wh']}")->assertJsonPath('data.1.dias', 7)->assertJsonPath('data.1.urgente', true);
        $this->como($t)->postJson("{$si}/{$s1['id']}/asignar", ['casillero' => 'BOX9999'])->assertUnprocessable()->assertJsonValidationErrors('casillero');
        $this->como($t)->postJson("{$si}/{$s1['id']}/asignar", ['casillero' => $f['casillero']])->assertOk()->assertJsonPath('data.identificado', true)
            ->assertJsonPath('data.cliente', 'Ximena Paz')->assertJsonPath('data.importe_usd', 45);
        $this->como($t)->postJson("{$si}/{$s1['id']}/asignar", ['casillero' => $f['casillero']])->assertUnprocessable();
        $this->como($t)->postJson("{$si}/{$s2['id']}/devolver")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($t)->postJson("{$si}/{$s2['id']}/devolver", ['motivo' => 'Nadie lo reclamó en 30 días'])->assertOk()->assertJsonPath('data.estado', 'DEVUELTO');
        $this->como($t)->getJson("{$si}?sucursal_id={$f['wh']}")->assertJsonCount(1, 'data');
        $this->tenant->run(fn () => $this->assertSame(3, Guia::where('tipo', 'BOX')->count()));
        tenancy()->end();

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/recepcion/buscar?q=X")->assertForbidden()->assertJsonPath('permiso', 'box.recibir');
    }
}
