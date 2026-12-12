<?php

namespace Tests\Feature\StageCli;

use App\Models\Cliente;
use App\Models\CobroQr;
use App\Models\Contacto;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\SolicitudRecojo;
use App\Models\VentanaRecojo;
use Illuminate\Support\Carbon;

/** StageCLI · CLI-05 a 09: pre-guía con recojo, pago QR, etiquetas y guía electrónica. */
class PreGuiaTest extends StageCliTestCase
{
    use PreparaEnvios;

    public function test_opciones_de_recojo_segun_hora_de_corte_y_ventanas_asignadas(): void
    {
        $this->preparar('test-cli-recojo-opciones');
        $o = "{$this->base}/cli/recojo/opciones?direccion_id={$this->casa}";

        // Sin ventanas asignadas: franjas mañana y tarde.
        $this->como($this->token)->getJson($o)->assertOk()->assertJsonPath('data.primera_fecha', '2026-12-01')
            ->assertJsonPath('data.modo', 'FRANJAS')->assertJsonCount(2, 'data.horarios')->assertJsonPath('data.aviso_corte', null);
        // A las 13:30 de La Paz la de la mañana ya terminó; después de las 17:00 (corte), el primer día es mañana.
        $this->travelTo(Carbon::parse('2026-12-01 13:30:00', 'America/La_Paz'));
        $this->como($this->token)->getJson($o)->assertJsonCount(1, 'data.horarios')->assertJsonPath('data.horarios.0.codigo', 'TARDE');
        $this->travelTo(Carbon::parse('2026-12-01 17:30:00', 'America/La_Paz'));
        $this->como($this->token)->getJson($o)->assertJsonPath('data.primera_fecha', '2026-12-02')->assertJsonPath('data.fecha', '2026-12-02')
            ->assertJsonPath('data.aviso_corte', fn ($a) => str_contains($a, 'hora de corte'));
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertUnprocessable()->assertJsonValidationErrors('recojo.fecha');

        // Con ventanas asignadas por el courier: solo esas (lun-vie 09-12) y un recojo fijo programado el miércoles.
        $this->tenant->run(function () {
            $cliente = Cliente::first();
            VentanaRecojo::create(['cliente_id' => $cliente->id, 'tipo' => 'A_DEMANDA', 'dias_semana' => [1, 2, 3, 4, 5], 'hora_desde' => '09:00', 'hora_hasta' => '12:00', 'vigente_desde' => '2026-11-01']);
            VentanaRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $this->casa, 'tipo' => 'FIJO', 'dias_semana' => [3], 'hora_desde' => '16:00', 'hora_hasta' => '17:00', 'vigente_desde' => '2026-11-01']);
            \DB::select('select fn_generar_recojos_programados(?)', ['2026-12-02']);
        });
        tenancy()->end();
        $this->como($this->token)->getJson("{$o}&fecha=2026-12-02")->assertOk()->assertJsonPath('data.modo', 'VENTANAS')
            ->assertJsonCount(2, 'data.horarios')->assertJsonPath('data.horarios.0.desde', '09:00')
            ->assertJsonPath('data.recojo_programado.desde', '16:00');
        // Fuera de sus ventanas: no; "incluir en mi recojo programado": sí, se suma al de las 16:00.
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['recojo' => ['fecha' => '2026-12-02']]))
            ->assertUnprocessable()->assertJsonValidationErrors('recojo.desde');
        $prog = $this->tenant->run(fn () => SolicitudRecojo::where('origen', 'PROGRAMADO')->value('id'));
        tenancy()->end();
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['recojo' => ['fecha' => '2026-12-02', 'programado' => true, 'desde' => null, 'hasta' => null]]))
            ->assertCreated()->assertJsonPath('data.recojo.solicitud_id', $prog);
    }

    public function test_preguia_con_recojo_y_pago_qr_hasta_la_factura(): void
    {
        $this->preparar('test-cli-preguia-qr');
        $e = "{$this->base}/cli/envios";

        $this->como($this->token)->postJson("{$e}/validar", $this->envio())->assertOk()->assertJsonPath('data.cotizacion.total', 40)
            ->assertJsonPath('data.modalidad_pago', 'PREPAGO');

        $r = $this->como($this->token)->withHeader('Idempotency-Key', 'envio-1')->postJson($e, $this->envio())->assertCreated()
            ->assertJsonPath('data.guia.estado', 'RAS')->assertJsonPath('data.guia.total', 40)->assertJsonPath('data.guia.medio_pago', 'QR')
            ->assertJsonPath('data.recojo.desde', '2026-12-01 14:00')->assertJsonPath('data.qr.estado', 'ESPERANDO')
            ->assertJsonPath('data.qr.segundos_restantes', 600);
        $guia = $r->json('data.guia.id');
        $this->assertStringContainsString('?guia=', $r->json('data.enlaces.seguimiento'));
        // Reintento con la misma Idempotency-Key: no duplica.
        $this->como($this->token)->withHeader('Idempotency-Key', 'envio-1')->postJson($e, $this->envio())->assertCreated()->assertJsonPath('data.guia.id', $guia);
        $this->withoutHeader('Idempotency-Key');

        $this->tenant->run(function () use ($guia) {
            $g = Guia::find($guia);
            $this->assertSame('WEB', $g->canal);
            $this->assertSame('Tocar timbre', $g->nota_recojo);
            $this->assertNotNull($g->cliente_usuario_id);
            $this->assertTrue($g->permite_cambios_destinatario);
            // "Guardar en mis destinatarios": queda el contacto con su dirección y la guía apunta a ella.
            $contacto = Contacto::where('nombre', 'Ana Flores')->firstOrFail();
            $this->assertSame($contacto->id, $g->contacto_destino_id);
            $this->assertSame($contacto->direcciones()->value('id'), $g->direccion_entrega_id);
        });
        tenancy()->end();

        // El QR: esperando → (aviso del banco) pagado → pago y factura.
        $this->como($this->token)->getJson("{$e}/{$guia}/qr")->assertOk()->assertJsonPath('data.estado', 'ESPERANDO');
        $codigo = $r->json('data.qr.codigo');
        $this->como($this->token)->postJson("{$this->base}/cli/pagos-qr/{$codigo}/simular-pago")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->como($this->token)->getJson("{$e}/{$guia}/qr")->assertJsonPath('data.estado', 'PAGADO')->assertJsonPath('data.qr', null);
        $this->como($this->token)->postJson("{$e}/{$guia}/qr")->assertUnprocessable();
        $this->tenant->run(function () use ($guia) {
            $pago = Pago::where('guia_id', $guia)->firstOrFail();
            $this->assertSame(['FLETE', 'QR', 'CONFIRMADO', 40.0], [$pago->concepto, $pago->medio, $pago->estado, (float) $pago->importe]);
            $this->assertSame('6543210', Factura::whereHas('guias', fn ($q) => $q->where('guia.id', $guia))->value('nit_ci'));
        });
        tenancy()->end();

        // Otro envío al mismo lugar y horario: se suma al mismo recojo.
        $otro = $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'MENSAJERO']]))->assertCreated()
            ->assertJsonPath('data.qr', null)->assertJsonPath('data.guia.medio_pago', 'MENSAJERO');
        $this->assertSame($r->json('data.recojo.solicitud_id'), $otro->json('data.recojo.solicitud_id'));

        // Etiquetas y guía electrónica (PDF); otro cliente no las ve.
        $this->como($this->token)->get("{$e}/{$guia}/etiquetas")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($this->token)->get("{$e}/{$guia}/guia-electronica")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->travel(46)->seconds();
        $ajeno = $this->registrarPersona('7777777', '70000001');
        $this->como($ajeno)->get("{$e}/{$guia}/etiquetas")->assertNotFound();
        $this->como($ajeno)->getJson("{$e}/{$guia}/qr")->assertNotFound();
        $this->como($ajeno)->postJson("{$this->base}/cli/pagos-qr/{$codigo}/simular-pago")->assertNotFound();
    }

    public function test_qr_vencido_se_genera_otro(): void
    {
        $this->preparar('test-cli-preguia-qr-vence');
        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated()->json('data.guia.id');

        $this->travel(11)->minutes();
        $this->como($this->token)->getJson("{$this->base}/cli/envios/{$guia}/qr")->assertOk()->assertJsonPath('data.estado', 'VENCIDO');
        $nuevo = $this->como($this->token)->postJson("{$this->base}/cli/envios/{$guia}/qr")->assertCreated()->assertJsonPath('data.estado', 'ESPERANDO')->json('data.codigo');
        $this->tenant->run(fn () => $this->assertSame(['VENCIDO', 'ESPERANDO'], CobroQr::orderBy('id')->pluck('estado')->all()));
        tenancy()->end();
        $this->assertNotNull($nuevo);
    }

    public function test_reglas_de_seguro_cod_credito_y_sucursales(): void
    {
        $this->preparar('test-cli-preguia-reglas');
        $e = "{$this->base}/cli/envios";
        $items = [['articulo' => 'Celular', 'marca' => 'Samsung', 'modelo' => 'A54', 'serie_imei' => '356789', 'estado' => 'NUEVO', 'cantidad' => 2, 'valor_unitario' => 500]];

        $this->como($this->token)->postJson($e, $this->envio(['entrega' => ['direccion' => null]]))->assertUnprocessable()->assertJsonValidationErrors('entrega');
        // Seguro: el servicio tiene que admitirlo, el CI del destinatario, la declaración y la suma de artículos.
        $seguro = ['categoria' => 'ELECTRONICO', 'valor_asegurado' => 1000, 'contenido' => 'Dos celulares', 'declaracion' => true, 'items' => $items];
        $this->como($this->token)->postJson($e, $this->envio(['servicio_id' => $this->std, 'seguro' => $seguro]))->assertUnprocessable()->assertJsonValidationErrors('seguro');
        $this->como($this->token)->postJson($e, $this->envio(['seguro' => [...$seguro, 'valor_asegurado' => 900]]))->assertUnprocessable()->assertJsonValidationErrors('seguro.valor_asegurado');
        $this->como($this->token)->postJson($e, $this->envio(['seguro' => [...$seguro, 'declaracion' => false]]))->assertUnprocessable()->assertJsonValidationErrors('seguro.declaracion');
        $sinCi = $this->envio(['seguro' => $seguro]);
        unset($sinCi['destinatario']['documento']);
        $this->como($this->token)->postJson($e, $sinCi)->assertUnprocessable()->assertJsonValidationErrors('destinatario.documento');
        // Asegurado: 40 + 1,5 % de 1000 y sin cambios del destinatario.
        $g = $this->como($this->token)->postJson($e, $this->envio(['seguro' => $seguro, 'pago' => ['medio' => 'MENSAJERO']]))->assertCreated()
            ->assertJsonPath('data.guia.total', 55)->json('data.guia.id');
        $this->tenant->run(fn () => $this->assertFalse(Guia::find($g)->permite_cambios_destinatario));
        tenancy()->end();

        // Contra entrega con flete por cobrar: no. Contra entrega pagando el flete al mensajero: sí.
        $this->como($this->token)->postJson($e, $this->envio(['monto_cod' => 1200, 'pago' => ['medio' => 'POR_COBRAR']]))->assertUnprocessable()->assertJsonValidationErrors('pago.medio');
        $this->como($this->token)->postJson($e, $this->envio(['monto_cod' => 1200, 'pago' => ['medio' => 'MENSAJERO']]))->assertCreated()
            ->assertJsonPath('data.guia.modalidad_pago', 'COD');
        $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'POR_COBRAR']]))->assertCreated()->assertJsonPath('data.guia.modalidad_pago', 'COLLECT');

        // Crédito: sin línea, no; con línea, va a la cuenta corriente (y respeta el disponible).
        $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'CREDITO']]))->assertUnprocessable()->assertJsonValidationErrors('pago.medio');
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 50, 'dias_credito' => 30]));
        tenancy()->end();
        $credito = $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'CREDITO']]))->assertCreated()
            ->assertJsonPath('data.guia.modalidad_pago', 'CREDITO')->json('data.guia.id');
        $this->tenant->run(fn () => $this->assertSame(40.0, (float) CuentaCorrienteMov::where('guia_id', $credito)->value('importe')));
        tenancy()->end();
        $this->como($this->token)->postJson($e, $this->envio(['pago' => ['medio' => 'CREDITO']]))->assertUnprocessable()->assertJsonValidationErrors('pago.medio');

        // Lo deja en la sucursal y el destinatario retira en otra: sin recojo, queda PRE y paga en sucursal.
        $this->como($this->token)->postJson($e, [...$this->envio(['pago' => ['medio' => 'MENSAJERO']]), 'entrega_courier' => 'SUCURSAL', 'sucursal_origen_id' => $this->scz,
            'recojo' => null, 'entrega' => ['sucursal_id' => $this->lpz]])->assertCreated()
            ->assertJsonPath('data.guia.estado', 'PRE')->assertJsonPath('data.recojo', null)->assertJsonPath('data.guia.medio_pago', 'SUCURSAL');
    }
}
