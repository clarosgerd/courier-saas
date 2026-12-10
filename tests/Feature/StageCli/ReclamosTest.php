<?php

namespace Tests\Feature\StageCli;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** StageCLI · CLI-16 Reclamos y su bandeja en StageADMIN. */
class ReclamosTest extends StageCliTestCase
{
    use PreparaEnvios;

    public function test_reclamo_de_punta_a_punta(): void
    {
        Storage::fake('local');
        $this->preparar('test-cli-reclamos');
        $this->usuario('admin@cli-rec.test');
        $items = [['articulo' => 'Celular', 'modelo' => 'A54', 'serie_imei' => '356789', 'estado' => 'NUEVO', 'cantidad' => 2, 'valor_unitario' => 500]];
        $asegurada = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'MENSAJERO'],
            'seguro' => ['categoria' => 'ELECTRONICO', 'valor_asegurado' => 1000, 'contenido' => 'Dos celulares', 'declaracion' => true, 'items' => $items]]))
            ->assertCreated()->json('data.guia.id');
        $r = "{$this->base}/cli/reclamos";
        $foto = fn () => UploadedFile::fake()->image('caja.jpg');

        // Daño sin foto: no. Más que lo asegurado: no.
        $this->como($this->token)->post($r, ['guia_id' => $asegurada, 'tipo' => 'DANO', 'descripcion' => 'Llegó roto'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('fotos');
        $this->como($this->token)->post($r, ['guia_id' => $asegurada, 'tipo' => 'DANO', 'descripcion' => 'Llegó roto', 'monto_reclamado' => 1500, 'fotos' => [$foto()]],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('monto_reclamado');

        $id = $this->como($this->token)->post($r, [
            'guia_id' => $asegurada, 'tipo' => 'DANO', 'descripcion' => 'Un celular llegó con la pantalla rota', 'monto_reclamado' => 500,
            'fotos' => [$foto(), $foto()], 'documentos' => [UploadedFile::fake()->create('factura.pdf', 50, 'application/pdf')],
            'datos_bancarios' => ['banco' => 'BNB', 'cuenta' => '1234567', 'titular' => 'Marco Quispe'],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.numero', 1)->assertJsonPath('data.estado.nombre', 'Recibido')->assertJsonPath('data.tope_asegurado', 1000)
            ->assertJsonPath('data.plazo_respuesta', '2026-12-11')->assertJsonCount(4, 'data.timeline')->json('data.id');
        // Otro reclamo igual mientras este sigue abierto: no.
        $this->como($this->token)->post($r, ['guia_id' => $asegurada, 'tipo' => 'DANO', 'descripcion' => 'x', 'fotos' => [$foto()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo');

        // El detalle del envío lista sus reclamos.
        $this->como($this->token)->getJson("{$this->base}/cli/envios/{$asegurada}")->assertJsonCount(1, 'data.reclamos')
            ->assertJsonPath('data.reclamos.0.id', $id)->assertJsonPath('data.reclamos.0.estado', 'Recibido');

        // La empresa: lo revisa, le escribe, lo aprueba (hasta lo asegurado) y lo paga.
        $admin = $this->token('admin@cli-rec.test');
        $a = "{$this->base}/admin/reclamos";
        $this->como($admin)->getJson($a)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.nombre', 'Marco Quispe');
        $this->como($admin)->postJson("{$a}/{$id}/revisar")->assertOk()->assertJsonPath('data.estado.codigo', 'EN_REVISION');
        $this->como($admin)->postJson("{$a}/{$id}/mensajes", ['texto' => 'Mandanos una foto del IMEI, por favor.'])->assertCreated();
        $this->assertSame('reclamo_actualizado', end($this->whatsapps)['plantilla']);
        $this->como($this->token)->post("{$r}/{$id}/mensajes", ['texto' => 'Ahí va.', 'adjuntos' => [$foto()]], ['Accept' => 'application/json'])->assertCreated();
        $this->como($admin)->postJson("{$a}/{$id}/aprobar", ['monto_aprobado' => 1200])->assertUnprocessable()->assertJsonValidationErrors('monto_aprobado');
        $this->como($admin)->postJson("{$a}/{$id}/pagar")->assertUnprocessable();
        $this->como($admin)->postJson("{$a}/{$id}/aprobar", ['monto_aprobado' => 500, 'resolucion' => 'Se repone el valor del equipo.'])->assertOk()
            ->assertJsonPath('data.estado.codigo', 'APROBADO')->assertJsonPath('data.monto_aprobado', 500);
        $this->como($admin)->postJson("{$a}/{$id}/pagar", ['referencia' => 'TRF-889'])->assertOk()->assertJsonPath('data.estado.codigo', 'PAGADO');

        // El cliente ve todo en la línea de tiempo y descarga los adjuntos.
        $t = $this->como($this->token)->getJson("{$r}/{$id}")->assertOk()->assertJsonPath('data.estado.nombre', 'Pagado')
            ->assertJsonPath('data.datos_bancarios.referencia_pago', 'TRF-889')->json('data.timeline');
        $this->assertSame(['Recibido', 'En revisión', 'Aprobado: Bs 500,00 — Se repone el valor del equipo.', 'Pagado (ref. TRF-889)'],
            array_values(array_column(array_filter($t, fn ($e) => $e['tipo'] === 'ESTADO'), 'texto')));
        $autores = array_column(array_filter($t, fn ($e) => $e['tipo'] === 'MENSAJE'), 'autor');
        $this->assertSame(['EMPRESA', 'CLIENTE'], array_values($autores));
        $foto1 = collect($t)->firstWhere('tipo', 'FOTO')['id'];
        $this->como($this->token)->get("{$r}/{$id}/adjuntos/{$foto1}")->assertOk();
        $this->como($this->token)->getJson($r)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.estado.codigo', 'PAGADO');

        // Rechazo, de otra guía (sin seguro: sin tope).
        $otra = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'MENSAJERO']]))->json('data.guia.id');
        $id2 = $this->como($this->token)->post($r, ['guia_id' => $otra, 'tipo' => 'DEMORA', 'descripcion' => 'Llegó 3 días tarde', 'monto_reclamado' => 40],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.numero', 2)->assertJsonPath('data.tope_asegurado', null)->json('data.id');
        $this->como($admin)->postJson("{$a}/{$id2}/rechazar")->assertUnprocessable();
        $this->como($admin)->postJson("{$a}/{$id2}/rechazar", ['resolucion' => 'Llegó dentro del plazo del servicio.'])->assertOk()->assertJsonPath('data.estado.codigo', 'RECHAZADO');

        // Otro cliente: ni reclama guías ajenas ni ve reclamos ajenos.
        $this->travel(46)->seconds();
        $ajeno = $this->registrarPersona('7777777', '70000001');
        $this->como($ajeno)->post($r, ['guia_id' => $otra, 'tipo' => 'DEMORA', 'descripcion' => 'x'], ['Accept' => 'application/json'])->assertNotFound();
        $this->como($ajeno)->getJson("{$r}/{$id}")->assertNotFound();
        $this->como($ajeno)->get("{$r}/{$id}/adjuntos/{$foto1}")->assertNotFound();
    }
}
