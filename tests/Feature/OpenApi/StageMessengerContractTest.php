<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageMESSENGER (`storage/openapi/stagemessenger-api.json`): la app del mensajero. */
class StageMessengerContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stagemessenger'));
    }

    public function test_rutas_de_la_app_del_mensajero(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach ([
            '/login', '/me', '/dispositivos', '/jornada/iniciar', '/jornada/arqueo', '/shipments',
            '/mensajero/posiciones', '/mensajero/observaciones', '/mensajero/mostrador', '/mensajero/carga/conteo', '/mensajero/guia-asistida', '/mensajero/guia-asistida/remitente', '/mensajero/guia-asistida/cotizacion', '/mensajero/mostrador/talonario/{numero}', '/mensajero/mostrador/guias', '/mensajero/mostrador/guias/{guia}/etiqueta', '/mensajero/mostrador/despacho', '/mensajero/mostrador/despachos/{despacho}/pdf', '/mensajero/observaciones/tipos', '/mensajero/carga/recibir-todo', '/mensajero/carga/muestra', '/mensajero/sin-impresora', '/mensajero/sin-impresora/reporte', '/mensajero/piezas/{pieza}/sticker', '/mensajero/piezas/{pieza}/numero-a-mano', '/mensajero/chat', '/mensajero/hoy', '/mensajero/ruta', '/mensajero/tareas/{tarea}', '/mensajero/bolsa', '/mensajero/carga', '/mensajero/carga/salir', '/mensajero/tareas/{tarea}/entrega', '/mensajero/tareas/{tarea}/cobros', '/mensajero/tareas/{tarea}/fallida', '/mensajero/tareas/{tarea}/recojo/completar', '/mensajero/guias/{guia}/etiqueta', '/mensajero/cierre', '/mensajero/cierre/cerrar', '/mensajero/sincronizacion', '/mensajero/avisos', '/mensajero/puntaje',
        ] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageMESSENGER");
        }
        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#^/(cli|log/|admin|merchant|mostrador|caja|facturas)#', $path, "{$path} no es de StageMESSENGER");
        }
        $this->assertSame([['bearer' => []]], $this->documento()['security']);
    }
}
