<?php

namespace Tests\Feature\StageCli;

use App\Actions\RecordGuiaEventoAction;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\SolicitudRecojo;

/** StageCLI · CLI-17 Crear devolución. */
class DevolucionesTest extends StageCliTestCase
{
    use PreparaEnvios;

    /** Un envío de 2 piezas de Santa Cruz a La Paz, ya entregado. */
    private function entregado(): string
    {
        $g = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio([
            'pago' => ['medio' => 'MENSAJERO'], 'piezas' => [['tipo_embalaje' => 'CAJA', 'peso_kg' => 2], ['tipo_embalaje' => 'CAJA', 'peso_kg' => 1]],
        ]))->assertCreated()->json('data.guia.id');
        $this->tenant->run(function () use ($g) {
            foreach (['REC', 'RUT', 'ENT'] as $e) {
                app(RecordGuiaEventoAction::class)->handle(Guia::find($g), ['estado' => $e]);
            }
        });
        tenancy()->end();

        return $g;
    }

    private function cuerpo(array $extra = []): array
    {
        return array_replace_recursive([
            'paga' => 'DEVUELVE',
            'devuelve' => ['nombre' => 'Ana Flores', 'celular' => '76543298',
                'direccion' => ['ciudad_id' => $this->lpb, 'calle' => 'Av. Arce', 'numero' => '2450', 'referencia' => 'Torre Sol', 'lat' => -16.51, 'lng' => -68.12]],
            'recojo' => ['modo' => 'DIRECCION', 'fecha' => '2026-12-02', 'desde' => '08:00', 'hasta' => '13:00'],
            'destino' => ['direccion_id' => $this->casa],
            'motivo' => 'Talla equivocada',
        ], $extra);
    }

    public function test_devolucion_de_un_envio_entregado(): void
    {
        $this->preparar('test-cli-devoluciones');
        $original = $this->entregado();
        $e = "{$this->base}/cli/envios";

        // Antes de entregarse no se devuelve.
        $pendiente = $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'MENSAJERO']]))->json('data.guia.id');
        $this->como($this->token)->getJson("{$e}/{$pendiente}/devolucion")->assertOk()->assertJsonPath('data.puede', false);
        $this->como($this->token)->postJson("{$e}/{$pendiente}/devolucion", $this->cuerpo())->assertUnprocessable()->assertJsonValidationErrors('guia');

        // Datos para prellenar: piezas, el que devuelve con su dirección y el destino sugerido.
        $this->como($this->token)->getJson("{$e}/{$original}/devolucion")->assertOk()->assertJsonPath('data.puede', true)
            ->assertJsonCount(2, 'data.piezas')->assertJsonPath('data.devuelve.nombre', 'Ana Flores')
            ->assertJsonPath('data.devuelve.direccion.calle', 'Av. Arce')->assertJsonPath('data.destino_sugerido.direccion_id', $this->casa);
        $piezas = $this->como($this->token)->getJson("{$e}/{$original}/devolucion")->json('data.piezas');

        // Devuelve una de las dos piezas, paga el que devuelve; se recoge en su dirección.
        $this->como($this->token)->postJson("{$e}/{$original}/devolucion", $this->cuerpo(['piezas' => ['NO-EXISTE']]))->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $r = $this->como($this->token)->postJson("{$e}/{$original}/devolucion", $this->cuerpo(['piezas' => [$piezas[0]['codigo']]]))->assertCreated()
            ->assertJsonPath('data.guia.estado', 'RAS')->assertJsonPath('data.guia.medio_pago', 'MENSAJERO')->assertJsonPath('data.guia.total', 40)
            ->assertJsonPath('data.recojo.desde', '2026-12-02 08:00')->assertJsonPath('data.qr', null);
        $retorno = $r->json('data.guia.id');
        $this->tenant->run(function () use ($retorno, $original) {
            $g = Guia::find($retorno);
            $this->assertTrue($g->es_retorno);
            $this->assertSame($original, $g->guia_original_id);
            $this->assertSame(1, (int) $g->total_piezas);
            $this->assertSame('Ana Flores', $g->remitente['nombre']);
            $this->assertTrue($g->imprime_mensajero);
            $this->assertSame('La Paz', $g->ciudadOrigen->nombre);
            $this->assertSame('Santa Cruz', $g->ciudadDestino->nombre);
            $this->assertTrue(SolicitudRecojo::find($g->solicitudesRecojo()->value('solicitud_recojo.id'))->direccion->sirve_recojo);
        });
        tenancy()->end();

        // Una sola devolución por envío; el enlace al que devuelve.
        $this->como($this->token)->postJson("{$e}/{$original}/devolucion", $this->cuerpo())->assertUnprocessable();
        $this->como($this->token)->postJson("{$e}/{$retorno}/enviar-enlace")->assertOk()->assertJsonPath('enlace', fn ($u) => str_contains($u, '?guia='));
        $this->assertSame('devolucion_enlace', end($this->whatsapps)['plantilla']);
        $this->assertSame('76543298', end($this->whatsapps)['celular']);
        $this->como($this->token)->postJson("{$e}/{$original}/enviar-enlace")->assertUnprocessable();
        $this->como($this->token)->getJson("{$e}/{$retorno}")->assertOk()->assertJsonPath('data.acciones.devolver', false)
            ->assertJsonPath('data.es_retorno', true)->assertJsonPath('data.guia_original.id', $original)->assertJsonPath('data.acciones.enviar_enlace', true);
        // El original enlaza a su devolución.
        $this->como($this->token)->getJson("{$e}/{$original}")->assertJsonPath('data.devolucion.id', $retorno)->assertJsonPath('data.es_retorno', false);
    }

    public function test_quien_paga_y_lo_lleva_a_sucursal(): void
    {
        $this->preparar('test-cli-devoluciones-pago');
        $e = "{$this->base}/cli/envios";

        // Paga el cliente sin crédito: QR.
        $a = $this->entregado();
        $this->como($this->token)->postJson("{$e}/{$a}/devolucion", $this->cuerpo(['paga' => 'REMITENTE']))->assertCreated()
            ->assertJsonPath('data.guia.medio_pago', 'QR')->assertJsonPath('data.qr.estado', 'ESPERANDO');

        // Paga el cliente con crédito: cargo en su cuenta corriente. El que devuelve lo deja en la sucursal y retira en otra.
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 500, 'dias_credito' => 30]));
        tenancy()->end();
        $b = $this->entregado();
        $retorno = $this->como($this->token)->postJson("{$e}/{$b}/devolucion", [...$this->cuerpo(['paga' => 'REMITENTE']),
            'recojo' => ['modo' => 'SUCURSAL', 'sucursal_id' => $this->lpz], 'destino' => ['sucursal_id' => $this->scz]])->assertCreated()
            ->assertJsonPath('data.guia.medio_pago', 'CREDITO')->assertJsonPath('data.guia.estado', 'PRE')->assertJsonPath('data.recojo', null)->json('data.guia.id');
        $this->tenant->run(fn () => $this->assertSame(40.0, (float) CuentaCorrienteMov::where('guia_id', $retorno)->value('importe')));
        tenancy()->end();

        // Otro cliente: 404.
        $this->travel(46)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->getJson("{$e}/{$b}/devolucion")->assertNotFound();
    }
}
