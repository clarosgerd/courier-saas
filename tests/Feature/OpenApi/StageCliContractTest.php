<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageCLI (`storage/openapi/stagecli-api.json`): solo `/cli/*`, con el ingreso sin token. */
class StageCliContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stagecli'));
    }

    public function test_solo_rutas_del_portal_e_ingreso_sin_token(): void
    {
        $doc = $this->documento();
        $paths = array_keys($doc['paths']);

        foreach (['/cli/acceso/codigo', '/cli/acceso', '/cli/registro', '/cli/registro/verificar', '/cli/me', '/cli/logout'] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageCLI");
        }
        foreach ($paths as $path) {
            $this->assertStringStartsWith('/cli/', $path, "{$path} no es de StageCLI");
        }

        $this->assertSame([['bearer' => []]], $doc['security']);
        foreach (['/cli/acceso/codigo', '/cli/acceso', '/cli/registro', '/cli/registro/verificar'] as $publico) {
            $this->assertSame([], $doc['paths'][$publico]['post']['security'], "{$publico} no debería pedir token");
        }
        $this->assertArrayNotHasKey('security', $doc['paths']['/cli/me']['get']);

        $registro = $doc['paths']['/cli/registro']['post']['requestBody']['content']['application/json']['schema']['properties'];
        foreach (['tipo', 'nombre', 'carnet', 'razon_social', 'nit', 'nombre_administrador', 'celular', 'email', 'acepta_terminos'] as $campo) {
            $this->assertArrayHasKey($campo, $registro, "POST /cli/registro: falta '{$campo}'");
        }
    }
}
