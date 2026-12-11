<?php

namespace Tests\Feature\StageMessenger;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Dispositivo;
use App\Models\Guia;
use App\Models\RangoNumeracion;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Transportista;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * StageMESSENGER · MSG-20/21 Mostrador móvil (flujo R): María, en Sucre, registra guías desde el
 * celular (talonario, numeración sin conexión y automática), imprime los stickers y arma el despacho
 * del día; en modo simplificado, rótulos y conteo de bultos.
 */
class MostradorMovilTest extends StageAdminTestCase
{
    public function test_nueva_guia_talonario_numeracion_del_celular_y_despacho_del_dia(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-msg-mostrador-movil');
        $maria = $this->usuario('maria@movil.test', 'agente_movil');
        $this->usuario('juan@movil.test', 'mensajero');
        $f = $this->tenant->run(function () use ($maria) {
            $sre = Ciudad::where('codigo', 'SRE')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $suc = Branch::create(['abreviatura' => 'SRE', 'name' => 'Sucre', 'city' => 'Sucre', 'ciudad_id' => $sre->id, 'address' => 'Calle Junín 1']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            User::find($maria)->sucursales()->sync([$suc->id]);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $sre->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 30, 'importe_kg_adicional' => 0]);
            $tr = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            // Talonario 500-549 entregado a María (Sucre) y la banda del celular 9000-9099.
            RangoNumeracion::create(['tipo' => 'GUIA', 'talonario' => true, 'sucursal_id' => $suc->id, 'desde' => 500, 'hasta' => 549, 'siguiente' => 500,
                'activo' => true, 'entregado_a' => 'María']);
            $cel = Dispositivo::create(['user_id' => $maria, 'identificador' => 'CEL-MARIA', 'modelo' => 'A14', 'plataforma' => 'ANDROID', 'estado' => 'ACTIVO', 'registrado_en' => now()]);
            RangoNumeracion::create(['tipo' => 'GUIA', 'dispositivo_id' => $cel->id, 'desde' => 9000, 'hasta' => 9099, 'siguiente' => 9000, 'activo' => true]);

            return ['sre' => $suc->id, 'lpz' => $lpz->id, 'lpb' => $lpb->id, 'servicio' => $servicio->id, 't' => $tr->id];
        });
        tenancy()->end();
        $t = $this->token('maria@movil.test');
        $cel = ['X-Dispositivo' => 'CEL-MARIA'];
        $mv = "{$this->base}/mensajero/mostrador";

        // El mensajero común no tiene el mostrador móvil.
        $this->como($this->token('juan@movil.test'))->getJson($mv)->assertForbidden();

        $this->como($t)->getJson($mv, $cel)->assertOk()->assertJsonPath('data.sucursal.abreviatura', 'SRE')
            ->assertJsonPath('data.sucursal.modo_operacion', 'COMPLETO')->assertJsonPath('data.numeracion.0.siguiente', 9000)
            ->assertJsonPath('data.numeracion.0.quedan', 100)->assertJsonPath('data.ciudades.0.nombre', 'La Paz');
        // Remitente con alta en línea (mostrador).
        $cliente = $this->como($t)->postJson("{$this->base}/mostrador/clientes", ['tipo_persona' => 'NATURAL', 'nombre' => 'Rosa Quispe', 'celular' => '72223333',
            'tipo_documento_codigo' => 'CI', 'nro_documento' => '5566778'])->assertCreated()->json('data.id');
        $envio = fn (array $extra = []) => [
            'cliente_id' => $cliente, 'servicio_id' => $f['servicio'], 'ciudad_destino_id' => $f['lpb'],
            'destinatario' => ['nombre' => 'Hugo Rojas', 'celular' => '76665555', 'direccion' => 'Calle 2, Miraflores'],
            'piezas' => [['peso_kg' => 1.5, 'tipo_envio' => 'CAJA_TERRESTRE']], 'modalidad_pago' => 'PREPAGO',
            'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50], ...$extra,
        ];

        // "Escanear talonario".
        $this->como($t)->getJson("{$mv}/talonario/500")->assertOk()->assertJsonPath('data.talonario.desde', 500);
        $this->como($t)->getJson("{$mv}/talonario/600")->assertUnprocessable()->assertJsonValidationErrors('numero');
        $g1 = $this->como($t)->postJson("{$mv}/guias", $envio(['numero' => 500]), ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.guia.numero', 500)->assertJsonPath('data.guia.canal', 'TALONARIO')->assertJsonPath('data.guia.estado', 'REC')->assertJsonPath('data.guia.piezas_detalle.0.nro', 1)
            ->assertJsonPath('data.cobro.cambio', 20)->assertJsonPath('data.rotulos', null)->json('data');
        $this->como($t)->getJson("{$mv}/talonario/500")->assertUnprocessable();
        // Numerada sin conexión con el rango del celular; y sin número (automática).
        $this->como($t)->postJson("{$mv}/guias", $envio(['numero' => 9000]), ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('numero');
        $this->como($t)->postJson("{$mv}/guias", $envio(['numero' => 9000]), $cel + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.guia.numero', 9000)->assertJsonPath('data.guia.canal', 'MOSTRADOR_MOVIL');
        $this->como($t)->postJson("{$mv}/guias", $envio(), ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.guia.canal', 'MOSTRADOR_MOVIL');

        // Guías del día, sticker ZPL y caja.
        $this->como($t)->getJson("{$mv}/guias")->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.2.numero', 500);
        $zpl = $this->como($t)->get("{$mv}/guias/{$g1['guia']['id']}/etiqueta")->assertOk();
        $this->assertStringContainsString('^XA', $zpl->getContent());
        $this->como($t)->getJson("{$this->base}/mostrador/caja")->assertOk()->assertJsonPath('data.efectivo', 90)->assertJsonPath('data.cantidad_cobros', 3);

        // MSG-21: despacho del día a La Paz; hay que leer cada bulto.
        $lista = $this->como($t)->getJson("{$mv}/despacho")->assertOk()->assertJsonPath('data.destinos.0.destino', 'LPZ')
            ->assertJsonPath('data.destinos.0.proximo_nodo', 'LPZ')->assertJsonPath('data.destinos.0.piezas', 3)->assertJsonPath('data.transportistas.0.nombre', 'Trans Copacabana')->json('data.destinos.0.guias');
        $codigos = collect($lista)->flatMap(fn ($g) => $g['piezas'])->all();
        $datos = ['transportista_id' => $f['t'], 'guia_transportista' => 'BOL-7781', 'salida_en' => '2026-12-01 20:00'];
        $this->como($t)->postJson("{$mv}/despacho", $datos + ['lecturas' => array_slice($codigos, 0, 2)], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonPath('codigo', 'FALTAN_BULTOS')->assertJsonCount(1, 'faltan');
        $d = $this->como($t)->postJson("{$mv}/despacho", $datos + ['lecturas' => $codigos], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.estado', 'EN_TRANSITO')->assertJsonPath('data.destino', 'LPZ')->assertJsonPath('data.manifiestos.0.piezas', 3)->json('data');
        $this->como($t)->get("{$mv}/despachos/{$d['id']}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->getJson("{$mv}/despacho")->assertOk()->assertJsonCount(0, 'data.destinos');
        $this->tenant->run(fn () => $this->assertSame('DES', Guia::where('numero', 500)->value('estado')));
        tenancy()->end();

        // Sucre pasa a modo simplificado: rótulo en vez de sticker y "Entrego N bultos".
        $this->tenant->run(fn () => Branch::whereKey($f['sre'])->update(['modo_operacion' => 'SIMPLIFICADO']));
        tenancy()->end();
        $r4 = $this->como($t)->postJson("{$mv}/guias", $envio(['numero' => 501]), ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
        $g4 = $r4['guia'];
        $dv = $this->tenant->run(fn () => Guia::find($g4['id'])->digito_verif);
        tenancy()->end();
        $this->assertSame("LPZ 501-{$dv} · 1/1", $r4['rotulos'][0]['rotulo']);
        $this->como($t)->getJson("{$mv}/guias")->assertOk()->assertJsonCount(4, 'data');
        $this->como($t)->postJson("{$mv}/despacho", $datos, ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('contado');
        $this->como($t)->postJson("{$mv}/despacho", $datos + ['contado' => 1], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
            ->assertJsonPath('data.manifiestos.0.piezas', 1);
        $this->tenant->run(function () use ($g4, $dv) {
            $this->assertSame('ROTULO', Guia::find($g4['id'])->piezas()->value('etiqueta_estado'));
            $this->assertSame(0, (int) \DB::table('conteo_bultos')->where('momento', 'SALIDA')->sum('diferencia'));
            $this->assertNotNull($dv);
        });
    }
}
