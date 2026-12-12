<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Notificacion;
use App\Support\WhatsApp\EnvioWhatsApp;
use App\Support\WhatsApp\WhatsAppSender;

/** StageADMIN · ADM-15 Plantillas de WhatsApp: editor, vista previa, envío automático por evento y estadística. */
class PlantillasApiTest extends StageAdminTestCase
{
    /** @var list<array{celular: string, plantilla: string, parametros: list<string>}> */
    public array $enviados = [];

    public bool $metaCaido = false;

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(WhatsAppSender::class, new class($test) implements WhatsAppSender
        {
            public function __construct(private PlantillasApiTest $test) {}

            public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
            {
                if ($this->test->metaCaido) {
                    throw new \RuntimeException('Meta respondió 500');
                }
                $this->test->enviados[] = compact('celular', 'plantilla', 'parametros');

                return new EnvioWhatsApp(ok: true, id: 'wamid.'.count($this->test->enviados));
            }

            public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
            {
                return $this->enviarPlantilla($celular, $plantilla, [$codigo]);
            }
        });
    }

    public function test_editor_vista_previa_envio_automatico_y_estadistica(): void
    {
        $this->empresa('test-sa-plantillas');
        $this->usuario('admin@sa-pla.test');
        $admin = $this->token('admin@sa-pla.test');
        $p = "{$this->base}/admin/plantillas";

        $this->como($admin)->getJson($p)->assertOk()
            ->assertJsonCount(13, 'data')
            ->assertJsonPath('data.2.evento', 'EN_CAMINO')
            ->assertJsonPath('data.2.plantilla', null)
            ->assertJsonPath('data.2.se_dispara_automaticamente', true);

        $texto = 'Hola {nombre}, tu envío {guia} está en camino. Seguilo acá: {enlace}';
        $this->como($admin)->putJson("{$p}/EN_CAMINO", ['cuerpo' => 'Hola {cliente}'])->assertUnprocessable()->assertJsonValidationErrors('cuerpo');
        $this->como($admin)->putJson("{$p}/EN_CAMINO", ['cuerpo' => $texto, 'estado_meta' => 'APROBADA'])
            ->assertUnprocessable()->assertJsonValidationErrors('plantilla_ext');
        $this->como($admin)->putJson("{$p}/EN_CAMINO", ['cuerpo' => $texto, 'botones' => array_fill(0, 4, ['tipo' => 'RESPUESTA', 'texto' => 'x'])])
            ->assertUnprocessable()->assertJsonValidationErrors('botones');
        $this->como($admin)->putJson("{$p}/INVENTADO", ['cuerpo' => $texto])->assertNotFound();

        $this->como($admin)->putJson("{$p}/EN_CAMINO", [
            'cuerpo' => $texto, 'plantilla_ext' => 'guia_en_camino', 'estado_meta' => 'APROBADA',
            'botones' => [['tipo' => 'URL', 'texto' => 'Ver envío', 'url' => 'https://x.test/{enlace}']],
        ])->assertCreated()
            ->assertJsonPath('data.se_envia', true)
            ->assertJsonPath('data.variables_meta.0.meta', '{{1}}')
            ->assertJsonPath('data.variables_meta.0.variable', '{nombre}')
            ->assertJsonPath('data.variables_meta.2.variable', '{enlace}');

        $this->como($admin)->postJson("{$p}/EN_CAMINO/vista-previa")->assertOk()
            ->assertJsonPath('data.texto', fn ($t) => str_starts_with($t, 'Hola Pedro Mamani, tu envío 100245 está en camino.'));

        // Intento fallido: plantilla aprobada; Entregado: solo borrador (no se envía).
        $this->como($admin)->putJson("{$p}/INTENTO_FALLIDO", ['cuerpo' => 'No pudimos entregar {guia}', 'plantilla_ext' => 'intento_fallido', 'estado_meta' => 'APROBADA'])->assertCreated();
        $this->como($admin)->putJson("{$p}/ENTREGADO", ['cuerpo' => 'Entregamos {guia}', 'plantilla_ext' => 'entregado'])->assertCreated()
            ->assertJsonPath('data.estado_meta', 'BORRADOR')->assertJsonPath('data.se_envia', false);

        // La operación dispara los avisos.
        $numero = $this->tenant->run(function () {
            $guia = (new CreateGuiaAction)->handle([
                'sender_name' => 'R', 'sender_phone' => '70000000', 'sender_address' => 'x',
                'recipient_name' => 'Pedro', 'recipient_phone' => '76543210', 'recipient_address' => 'y',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            ]);
            $eventos = new RecordGuiaEventoAction;
            $eventos->handle($guia, ['estado' => 'RUT']);              // En camino → se envía
            $eventos->handle($guia->fresh(), ['estado' => 'ENT']);     // Entregado → borrador, no se envía
            $this->metaCaido = true;
            $eventos->handle($guia->fresh(), ['estado' => 'NEN']);     // Intento fallido → Meta caído → FALLIDA

            return (string) $guia->numero;
        });
        tenancy()->end();

        $this->assertCount(1, $this->enviados);
        $this->assertSame('76543210', $this->enviados[0]['celular']);
        $this->assertSame('guia_en_camino', $this->enviados[0]['plantilla']);
        $this->assertSame(['Pedro', $numero], array_slice($this->enviados[0]['parametros'], 0, 2));
        $this->assertStringContainsString("test-sa-plantillas.courier-saas.test/?guia={$numero}", $this->enviados[0]['parametros'][2]);

        $this->assertSame('Meta respondió 500', $this->tenant->run(fn () => Notificacion::where('evento', 'INTENTO_FALLIDO')->value('error')));
        tenancy()->end();

        $this->como($admin)->getJson($p)->assertOk()
            ->assertJsonPath('data.2.estadistica.enviados', 1)
            ->assertJsonPath('data.5.evento', 'INTENTO_FALLIDO')
            ->assertJsonPath('data.5.estadistica.fallidos', 1)
            ->assertJsonPath('data.4.estadistica.enviados', 0);

        // Prueba de envío: exige plantilla aprobada.
        $this->metaCaido = false;
        $this->como($admin)->postJson("{$p}/ENTREGADO/probar", ['celular' => '70011122'])->assertUnprocessable();
        $this->como($admin)->postJson("{$p}/EN_CAMINO/probar", ['celular' => '70011122'])->assertStatus(202)->assertJsonPath('data.estado', 'ENVIADA');
        $this->assertSame('70011122', end($this->enviados)['celular']);
    }
}
