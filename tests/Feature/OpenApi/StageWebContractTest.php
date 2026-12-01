<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageWEB (`storage/openapi/stageweb-api.json`): el sitio público, sin login. */
class StageWebContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stageweb'));
    }

    public function test_rutas_de_stageweb(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach (['/web/inicio', '/web/rastreo', '/web/rastreo/{numero}', '/web/rastreo/encadenado/{token}', '/web/cotizar', '/web/servicios', '/web/servicios/{codigo}', '/web/sucursales', '/web/preguntas', '/web/paginas/{slug}', '/web/contacto', '/web/empresas', '/web/facturas/consulta', '/web/casillero', '/web/casillero/cotizar'] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageWEB");
        }
        foreach ($paths as $path) {
            $this->assertStringStartsWith('/web/', $path, "{$path} no es de StageWEB");
        }
        // Sin login: cada operación declara seguridad vacía.
        foreach ($this->documento()['paths'] as $path => $metodos) {
            foreach ($metodos as $metodo => $op) {
                $this->assertSame([], $op['security'] ?? null, "{$metodo} {$path} no debería pedir token");
            }
        }
    }
}
