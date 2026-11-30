<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageAIR (`storage/openapi/stageair-api.json`): la carga aérea doméstica. */
class StageAirContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stageair'));
    }

    public function test_rutas_de_stageair(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach (['/login', '/me', '/air/aceptaciones', '/air/aceptaciones/cotizar', '/air/vuelos/sugeridos', '/air/awb/{guia}', '/air/inspecciones', '/air/vuelos', '/air/vuelos/importar', '/air/vuelos/{vuelo}', '/air/vuelos/{vuelo}/estado', '/air/vuelos/{vuelo}/planificacion', '/air/vuelos/{vuelo}/planificacion/asignar', '/air/vuelos/{vuelo}/planificacion/desembarcar', '/air/vuelos/{vuelo}/uld', '/air/uld/{uld}/lecturas', '/air/uld/{uld}/cerrar', '/air/vuelos/{vuelo}/manifiesto', '/air/vuelos/{vuelo}/manifiesto/pdf', '/air/vuelos/{vuelo}/cerrar', '/air/vuelos/{vuelo}/despegue', '/air/llegadas', '/air/vuelos/{vuelo}/arribo', '/air/vuelos/{vuelo}/recepcion', '/air/vuelos/{vuelo}/recepcion/lecturas', '/air/vuelos/{vuelo}/recepcion/cerrar', '/air/entregas', '/air/entregas/{guia}', '/air/interlinea/convenios', '/air/interlinea/convenios/{convenio}/aprobar', '/air/interlinea/entregas', '/air/interlinea/entregas/{guia}'] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageAIR");
        }
        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#^/(cli|log/|admin|mensajero|merchant|mostrador)#', $path, "{$path} no es de StageAIR");
        }
        $this->assertSame([['bearer' => []]], $this->documento()['security']);
    }
}
