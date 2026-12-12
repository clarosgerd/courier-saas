<?php

namespace Tests\Feature\StageCli;

use App\Support\Cli\CodigoAcceso;
use App\Support\WhatsApp\EnvioWhatsApp;
use App\Support\WhatsApp\WhatsAppSender;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Base de las pruebas de StageCLI: la empresa (con su admin, como StageADMIN) y un WhatsApp falso que
 * guarda los mensajes, para leer el código de acceso que "llegó" al celular.
 */
abstract class StageCliTestCase extends StageAdminTestCase
{
    /** @var list<array{celular: string, plantilla: string, parametros: list<string>}> */
    public array $whatsapps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(WhatsAppSender::class, new class($test) implements WhatsAppSender
        {
            public function __construct(private StageCliTestCase $test) {}

            public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
            {
                $this->test->whatsapps[] = compact('celular', 'plantilla', 'parametros');

                return new EnvioWhatsApp(ok: true);
            }

            public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
            {
                return $this->enviarPlantilla($celular, $plantilla, [$codigo]);
            }
        });
    }

    /** El último código de acceso enviado (opcionalmente, a ese celular). */
    protected function ultimoCodigo(?string $celular = null): ?string
    {
        foreach (array_reverse($this->whatsapps) as $w) {
            if ($w['plantilla'] === 'codigo_acceso' && ($celular === null || $w['celular'] === $celular)) {
                return $w['parametros'][0];
            }
        }

        return null;
    }

    /** Registra una persona (alta automática por defecto) y devuelve su token. */
    protected function registrarPersona(string $carnet = '6543210', string $celular = '71234567', array $extra = []): string
    {
        $solicitud = $this->postJson("{$this->base}/cli/registro", [
            'tipo' => 'PERSONA', 'nombre' => 'Marco Quispe', 'carnet' => $carnet, 'celular' => $celular, 'acepta_terminos' => true,
        ] + $extra)->assertOk()->json('solicitud');
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds(); // que el próximo pedido de código a ese celular no espere

        return $this->postJson("{$this->base}/cli/registro/verificar", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])
            ->assertCreated()->json('token');
    }
}
