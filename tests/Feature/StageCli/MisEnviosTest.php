<?php

namespace Tests\Feature\StageCli;

use App\Actions\RecordGuiaEventoAction;
use App\Models\Cliente;
use App\Models\CobroQr;
use App\Models\CuentaCorrienteMov;
use App\Models\Guia;
use App\Models\IntentoEntrega;
use App\Models\SolicitudRecojo;
use Illuminate\Support\Carbon;

/** StageCLI · CLI-03 Inicio, CLI-11 Mis envíos, CLI-12 Detalle y CLI-10 Mis recojos. */
class MisEnviosTest extends StageCliTestCase
{
    use PreparaEnvios;

    private function crear(array $extra = []): string
    {
        return $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio($extra))->assertCreated()->json('data.guia.id');
    }

    /** Lo que pasaría en la operación: estados registrados por el personal o el mensajero. */
    private function avanzar(string $guia, array $estados, ?array $entrega = null): void
    {
        $this->tenant->run(function () use ($guia, $estados, $entrega) {
            $g = Guia::find($guia);
            foreach ($estados as $estado) {
                app(RecordGuiaEventoAction::class)->handle($g->fresh(), ['estado' => $estado, 'pod_photo_url' => $estado === 'ENT' ? 'pod/foto.jpg' : null]);
            }
            if ($entrega) {
                IntentoEntrega::create(['modo' => 'VENTANILLA', 'sucursal_id' => $this->lpz, 'guia_id' => $guia, 'resultado' => 'ENTREGADO', 'receptor_nombre' => $entrega[0], 'receptor_doc' => $entrega[1], 'ocurrido_en' => now()]);
            }
        });
        tenancy()->end();
    }

    public function test_inicio_lista_filtros_detalle_y_exportar(): void
    {
        $this->preparar('test-cli-mis-envios');
        $entregada = $this->crear(['pago' => ['medio' => 'MENSAJERO']]);
        $fallida = $this->crear(['destinatario' => ['nombre' => 'Pedro Mamani', 'celular' => '70011223'], 'pago' => ['medio' => 'MENSAJERO']]);
        $porCobrar = $this->crear(['destinatario' => ['nombre' => 'Lucía Vargas', 'celular' => '70099887'], 'pago' => ['medio' => 'POR_COBRAR']]);
        $this->avanzar($entregada, ['REC', 'ALO', 'DES', 'ARR', 'RUT', 'ENT'], ['Ana Flores', '7845123']);
        $this->avanzar($fallida, ['REC', 'RUT', 'NEN']);
        $this->avanzar($porCobrar, ['REC', 'RUT']);

        $this->como($this->token)->getJson("{$this->base}/cli/inicio")->assertOk()
            ->assertJsonPath('data.saludo', 'Hola, Marco')
            ->assertJsonPath('data.kpis.activos', 2)->assertJsonPath('data.kpis.entregados_mes', 1)->assertJsonPath('data.kpis.con_incidencia', 1)
            ->assertJsonCount(1, 'data.en_camino_hoy')->assertJsonPath('data.en_camino_hoy.0.id', $porCobrar)
            ->assertJsonCount(2, 'data.activos')->assertJsonPath('data.credito', null);

        $l = "{$this->base}/cli/envios";
        $this->como($this->token)->getJson($l)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 3);
        $this->como($this->token)->getJson("{$l}?filtro=entregados")->assertJsonCount(1, 'data')->assertJsonPath('data.0.estado.nombre', 'Entregado');
        $this->como($this->token)->getJson("{$l}?filtro=incidencia")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fallida)
            ->assertJsonPath('data.0.con_incidencia', true);
        $this->como($this->token)->getJson("{$l}?filtro=por_cobrar")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $porCobrar);
        $this->como($this->token)->getJson("{$l}?q=pedro")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fallida);
        $this->como($this->token)->getJson("{$l}?q=70099")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $porCobrar);
        $this->como($this->token)->get("{$l}/exportar?filtro=activos")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        // Detalle: timeline público (sin estados internos, uno por momento), prueba de entrega con CI parcial.
        $d = $this->como($this->token)->getJson("{$l}/{$entregada}")->assertOk()
            ->assertJsonPath('data.estado.codigo', 'ENT')->assertJsonPath('data.prueba_entrega.recibio', 'Ana Flores')
            ->assertJsonPath('data.prueba_entrega.documento', '•••123')->assertJsonPath('data.prueba_entrega.tiene_foto', true)
            ->assertJsonPath('data.acciones.anular', false)->assertJsonPath('data.acciones.constancia', true)
            ->assertJsonPath('data.importes.total', 40)->json('data.timeline');
        $titulos = array_column($d, 'titulo');
        // "Por recoger" lo graba la base con su hora real (`fn_confirmar_preguia`) y el test fija la hora de la app:
        // según a qué hora corra, puede quedar antes o después de los demás. Se verifica que esté, no su lugar.
        $this->assertContains('Por recoger', $titulos);
        $this->assertContains('Entregado', $titulos);
        $this->assertNotContains('Registrado', $titulos); // PRE no es público
        $this->como($this->token)->get("{$l}/{$entregada}/constancia")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($this->token)->get("{$l}/{$fallida}/constancia")->assertUnprocessable();

        // Duplicar: los datos para el asistente, que sirven para un envío nuevo.
        $dup = $this->como($this->token)->postJson("{$l}/{$entregada}/duplicar")->assertOk()->assertJsonPath('data.recojo.direccion_id', $this->casa)
            ->assertJsonPath('data.piezas.0.tipo_embalaje', 'SOBRE')->json('data');
        $dup['recojo'] += ['fecha' => '2026-12-01', 'desde' => '14:00', 'hasta' => '19:00'];
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $dup)->assertCreated();

        // De otro cliente: 404.
        $this->travel(46)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->getJson("{$l}/{$entregada}")->assertNotFound();
        $this->como($otro)->getJson($l)->assertJsonCount(0, 'data');
    }

    public function test_anular_antes_del_recojo(): void
    {
        $this->preparar('test-cli-anular');
        $a = $this->crear(); // QR esperando
        $b = $this->crear(['pago' => ['medio' => 'MENSAJERO']]);
        $l = "{$this->base}/cli/envios";

        $this->como($this->token)->postJson("{$l}/{$a}/anular")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($this->token)->postJson("{$l}/{$a}/anular", ['motivo' => 'Me equivoqué de dirección'])->assertOk()
            ->assertJsonPath('data.estado.codigo', 'ANU')->assertJsonPath('data.acciones.anular', false);
        $this->tenant->run(function () use ($a) {
            $this->assertSame('ANULADO', CobroQr::where('guia_id', $a)->value('estado'));
            // El recojo sigue (tiene la otra guía), con una guía menos.
            $r = SolicitudRecojo::first();
            $this->assertSame('PUBLICADA', $r->estado);
            $this->assertSame(1, $r->guias()->count());
        });
        tenancy()->end();
        // La última guía del recojo: el recojo se cancela.
        $this->como($this->token)->postJson("{$l}/{$b}/anular", ['motivo' => 'Ya no lo envío'])->assertOk();
        $this->tenant->run(fn () => $this->assertSame('CANCELADA', SolicitudRecojo::first()->estado));
        tenancy()->end();

        // Pagada: se pide a la empresa. Recogida: ya no.
        $pagada = $this->crear();
        $codigo = $this->como($this->token)->getJson("{$l}/{$pagada}/qr")->json('data.codigo');
        $this->como($this->token)->postJson("{$this->base}/cli/pagos-qr/{$codigo}/simular-pago")->assertOk();
        // El detalle ya no ofrece anularla.
        $this->como($this->token)->getJson("{$l}/{$pagada}")->assertOk()->assertJsonPath('data.acciones.anular', false)->assertJsonCount(1, 'data.pagos');
        $this->como($this->token)->postJson("{$l}/{$pagada}/anular", ['motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('guia');
        $recogida = $this->crear(['pago' => ['medio' => 'MENSAJERO']]);
        $this->avanzar($recogida, ['REC']);
        $this->como($this->token)->postJson("{$l}/{$recogida}/anular", ['motivo' => 'x'])->assertUnprocessable();

        // A crédito: anular revierte el cargo.
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 500, 'dias_credito' => 30]));
        tenancy()->end();
        $credito = $this->crear(['pago' => ['medio' => 'CREDITO']]);
        $this->como($this->token)->postJson("{$l}/{$credito}/anular", ['motivo' => 'Duplicado'])->assertOk();
        $this->tenant->run(fn () => $this->assertSame(0.0, (float) CuentaCorrienteMov::where('guia_id', $credito)->sum('importe')));
        tenancy()->end();
    }

    public function test_mis_recojos_cambiar_cancelar_horario_especial_y_reprogramar(): void
    {
        $this->preparar('test-cli-mis-recojos');
        $this->usuario('admin@cli-rec.test');
        $g1 = $this->crear(['pago' => ['medio' => 'MENSAJERO']]);
        $r = "{$this->base}/cli/recojos";

        $id = $this->como($this->token)->getJson($r)->assertOk()->assertJsonCount(1, 'data.proximos')
            ->assertJsonPath('data.proximos.0.estado.nombre', 'Por recoger')->assertJsonPath('data.proximos.0.guias.0.id', $g1)
            ->assertJsonPath('data.proximos.0.acciones.cambiar_horario', true)->json('data.proximos.0.id');

        // Cambiar horario: a uno ofrecido sí; a uno que no se ofrece, no (y se sugiere el horario especial).
        $this->como($this->token)->patchJson("{$r}/{$id}", ['fecha' => '2026-12-02', 'desde' => '08:00', 'hasta' => '13:00'])->assertOk()
            ->assertJsonPath('data.desde', '2026-12-02 08:00');
        $this->como($this->token)->patchJson("{$r}/{$id}", ['fecha' => '2026-12-02', 'desde' => '20:00', 'hasta' => '21:00'])->assertUnprocessable()
            ->assertJsonValidationErrors('desde');

        // Horario especial: queda esperando; la empresa lo aprueba y el recojo pasa a ese horario.
        $this->como($this->token)->postJson("{$r}/{$id}/horario-especial", ['fecha' => '2026-12-02', 'desde' => '20:00', 'hasta' => '21:00', 'motivo' => 'Salgo tarde'])
            ->assertCreated()->assertJsonPath('data.horario_especial.estado', 'PENDIENTE');
        $this->como($this->token)->postJson("{$r}/{$id}/horario-especial", ['fecha' => '2026-12-02', 'desde' => '20:00', 'hasta' => '21:00'])->assertUnprocessable();
        $admin = $this->token('admin@cli-rec.test');
        $h = $this->como($admin)->getJson("{$this->base}/admin/clientes/horarios-especiales")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pedido.motivo', 'Salgo tarde')->json('data.0.id');
        $this->como($admin)->postJson("{$this->base}/admin/clientes/horarios-especiales/{$h}/aprobar")->assertOk()->assertJsonPath('data.estado', 'APROBADO');
        $this->como($this->token)->getJson($r)->assertJsonPath('data.proximos.0.desde', '2026-12-02 20:00')
            ->assertJsonPath('data.proximos.0.horario_especial.estado', 'APROBADO');

        // Cancelar: la guía vuelve a borrador y el recojo pasa al historial.
        $this->como($this->token)->postJson("{$r}/{$id}/cancelar")->assertOk()->assertJsonPath('data.estado.codigo', 'CANCELADA');
        $this->tenant->run(fn () => $this->assertSame('PRE', Guia::find($g1)->estado));
        tenancy()->end();
        $this->como($this->token)->getJson($r)->assertJsonCount(0, 'data.proximos')->assertJsonCount(1, 'data.historial');
        $this->como($this->token)->postJson("{$r}/{$id}/cancelar")->assertUnprocessable();

        // Recojo fallido: se reprograma con las mismas guías.
        $g2 = $this->crear(['pago' => ['medio' => 'MENSAJERO']]);
        $fallido = $this->tenant->run(function () use ($g2) {
            $s = Guia::find($g2)->solicitudesRecojo()->first();
            $s->update(['estado' => 'FALLIDA']);

            return $s->id;
        });
        tenancy()->end();
        $nuevo = $this->como($this->token)->postJson("{$r}/{$fallido}/reprogramar", ['fecha' => '2026-12-03', 'desde' => '14:00', 'hasta' => '19:00'])
            ->assertCreated()->assertJsonPath('data.guias.0.id', $g2)->assertJsonPath('data.desde', '2026-12-03 14:00')->json('data.id');
        $this->assertNotSame($fallido, $nuevo);

        // Otro cliente no toca recojos ajenos.
        $this->travelTo(Carbon::parse('2026-12-01 11:00:00'));
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->postJson("{$r}/{$nuevo}/cancelar")->assertNotFound();
    }
}
