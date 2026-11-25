<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarNotificacion;
use App\Models\MensajeEntrante;
use App\Models\MetaMensaje;
use App\Models\Notificacion;
use App\Models\PlantillaNotificacion;
use Illuminate\Support\Facades\Http;

/** ADM-15 · Webhook de Meta: wamid al enviar, verificación, firma, estados, botones, texto y plantillas. */
class MetaWebhookTest extends StageAdminTestCase
{
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = 'http://'.parse_url(config('app.url'), PHP_URL_HOST).'/api/webhooks/meta/whatsapp';
        config([
            'services.whatsapp.driver' => 'meta', 'services.whatsapp.meta.token' => 'tok', 'services.whatsapp.meta.phone_number_id' => '999',
            'services.whatsapp.meta.app_secret' => 's3cret', 'services.whatsapp.meta.verify_token' => 'vtok',
        ]);
    }

    private function aviso(array $cambios): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => $cambios]]];
    }

    private function postFirmado(array $payload, ?string $firma = null)
    {
        $cuerpo = json_encode($payload);

        return $this->call('POST', $this->url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $firma ?? 'sha256='.hash_hmac('sha256', $cuerpo, 's3cret'),
        ], $cuerpo);
    }

    private function estado(string $wamid, string $estado, int $ts, array $extra = []): array
    {
        return ['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'statuses' => [['id' => $wamid, 'status' => $estado, 'timestamp' => (string) $ts, 'recipient_id' => '59170000001', ...$extra]]]];
    }

    public function test_estados_respuestas_y_plantillas_llegan_a_la_empresa(): void
    {
        $this->empresa('test-sa-meta');
        [$a, $b, $plantilla] = $this->tenant->run(function () {
            $p = PlantillaNotificacion::create(['evento' => 'EN_RUTA', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'guia_en_camino', 'cuerpo' => 'Hola {nombre}', 'estado_meta' => 'PENDIENTE']);
            $nueva = fn (string $cel) => Notificacion::create(['plantilla_id' => $p->id, 'evento' => 'EN_RUTA', 'canal' => 'WHATSAPP', 'destino' => $cel, 'estado' => 'PENDIENTE'])->id;
            $a = $nueva('70000001');
            $b = $nueva('70000002');

            // Envío real (driver meta): queda el wamid en la notificación y la ruta central.
            Http::fake(['graph.facebook.com/*' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.A']]], 200)
                ->push(['messages' => [['id' => 'wamid.B']]], 200)]);
            dispatch_sync(new EnviarNotificacion($a, ['Ana']));
            dispatch_sync(new EnviarNotificacion($b, ['Beto']));

            return [$a, $b, $p->id];
        });
        tenancy()->end();
        $this->assertSame('test-sa-meta', MetaMensaje::find('wamid.A')->tenant_id);
        $this->assertSame('59170000002', MetaMensaje::find('wamid.B')->telefono);

        // Verificación de la suscripción.
        $this->get("{$this->url}?hub.mode=subscribe&hub.verify_token=vtok&hub.challenge=12345")->assertOk()->assertSee('12345');
        $this->get("{$this->url}?hub.mode=subscribe&hub.verify_token=otro&hub.challenge=12345")->assertForbidden();

        // Firma: sin firma válida no entra nada.
        $this->postFirmado($this->aviso([$this->estado('wamid.A', 'read', 1_790_000_000)]), 'sha256=falsa')->assertUnauthorized();
        $this->assertSame('ENVIADA', $this->tenant->run(fn () => Notificacion::find($a)->estado));
        tenancy()->end();

        // Estados fuera de orden: leído antes que entregado → queda LEIDA (no retrocede).
        $this->postFirmado($this->aviso([$this->estado('wamid.A', 'read', 1_790_000_300)]))->assertOk();
        $this->postFirmado($this->aviso([$this->estado('wamid.A', 'delivered', 1_790_000_100)]))->assertOk();
        // B falla en Meta (por ejemplo, número sin WhatsApp).
        $this->postFirmado($this->aviso([$this->estado('wamid.B', 'failed', 1_790_000_200, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]])]))->assertOk();

        // Respuestas: botón de la plantilla (cita wamid.A; repetido no suma dos veces), texto suelto
        // de B (se liga a la empresa por el número) y uno de un número desconocido (se descarta).
        $boton = ['from' => '59170000001', 'id' => 'wamid.IN1', 'timestamp' => '1790000400', 'type' => 'button',
            'context' => ['from' => '59100000000', 'id' => 'wamid.A'], 'button' => ['text' => 'Ver envío', 'payload' => 'VER']];
        $mensajes = fn (array $m) => ['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'messages' => [$m]]];
        $this->postFirmado($this->aviso([$mensajes($boton)]))->assertOk();
        $this->postFirmado($this->aviso([$mensajes($boton)]))->assertOk();
        $this->postFirmado($this->aviso([$mensajes(['from' => '59170000002', 'id' => 'wamid.IN2', 'timestamp' => '1790000500', 'type' => 'text', 'text' => ['body' => 'No estoy en casa']])]))->assertOk();
        $this->postFirmado($this->aviso([$mensajes(['from' => '59179999999', 'id' => 'wamid.IN3', 'type' => 'text', 'text' => ['body' => 'hola']])]))->assertOk();

        // Aprobación de la plantilla en Meta.
        $this->postFirmado($this->aviso([['field' => 'message_template_status_update', 'value' => [
            'event' => 'APPROVED', 'message_template_name' => 'guia_en_camino', 'message_template_language' => 'es',
        ]]]))->assertOk();

        $this->tenant->run(function () use ($a, $b, $plantilla) {
            $na = Notificacion::find($a);
            $this->assertSame(['LEIDA', 1], [$na->estado, $na->clics]);
            $this->assertSame('2026-09-21 14:15:00', $na->entregada_en->format('Y-m-d H:i:s')); // delivered (ts 1790000100, UTC de reloj)
            $this->assertSame('2026-09-21 14:18:20', $na->leida_en->format('Y-m-d H:i:s'));
            $nb = Notificacion::find($b);
            $this->assertSame(['FALLIDA', '131026 Message undeliverable'], [$nb->estado, $nb->error]);

            $this->assertSame(2, MensajeEntrante::count());
            $boton = MensajeEntrante::where('proveedor_id', 'wamid.IN1')->first();
            $this->assertSame(['BOTON', 'Ver envío', $a], [$boton->tipo, $boton->contenido, $boton->notificacion_id]);
            $texto = MensajeEntrante::where('proveedor_id', 'wamid.IN2')->first();
            $this->assertSame(['TEXTO', 'No estoy en casa', null], [$texto->tipo, $texto->contenido, $texto->notificacion_id]);

            $this->assertSame('APROBADA', PlantillaNotificacion::find($plantilla)->estado_meta);
        });
        tenancy()->end();
    }

    public function test_sin_app_secret_no_acepta_avisos_y_un_fallo_de_envio_queda_fallida(): void
    {
        config(['services.whatsapp.meta.app_secret' => null]);
        $this->postFirmado($this->aviso([]))->assertStatus(503);

        $this->empresa('test-sa-meta-fallo');
        $estado = $this->tenant->run(function () {
            $p = PlantillaNotificacion::create(['evento' => 'EN_RUTA', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'guia_en_camino', 'cuerpo' => 'x']);
            $id = Notificacion::create(['plantilla_id' => $p->id, 'evento' => 'EN_RUTA', 'canal' => 'WHATSAPP', 'destino' => '70000003', 'estado' => 'PENDIENTE'])->id;
            Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token']], 401)]);
            dispatch_sync(new EnviarNotificacion($id));

            return Notificacion::find($id)->only(['estado', 'error', 'proveedor_id']);
        });
        tenancy()->end();
        $this->assertSame(['estado' => 'FALLIDA', 'error' => 'Invalid OAuth access token', 'proveedor_id' => null], $estado);
    }
}
