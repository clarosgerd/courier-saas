<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageLOG (`storage/openapi/stagelog-api.json`): sus rutas y las que reusa de StageADMIN. */
class StageLogContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stagelog'));
    }

    public function test_rutas_de_stagelog_y_las_reusadas(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach ([
            '/login', '/me', '/log/torre', '/log/observaciones', '/log/observaciones/{observacion}', '/log/observaciones/{observacion}/division/vista', '/log/observaciones/{observacion}/dividir', '/log/observaciones/{observacion}/reclasificar', '/log/observaciones/{observacion}/resolver', '/log/observaciones/retenidas', '/log/observaciones/{observacion}/liberar', '/log/minidespachos', '/log/minidespachos/{minidespacho}/lecturas', '/log/minidespachos/{minidespacho}/listo', '/log/minidespachos/{minidespacho}/pdf', '/log/descargas', '/log/descargas/{minidespacho}/recibir-todo', '/log/descargas/{minidespacho}/conteo', '/log/minidespachos/{minidespacho}/conteo', '/log/descargas/{minidespacho}/lecturas', '/log/descargas/{minidespacho}/buscar', '/log/descargas/{minidespacho}/cerrar', '/log/etiquetas-manuales', '/log/etiquetas-manuales/{etiqueta}/confirmar', '/log/etiquetas-manuales/{etiqueta}/sticker', '/log/chats', '/log/chats/{chat}/mensajes', '/log/recojos', '/log/recojos/{recojo}/asignar', '/log/recojos/asignacion-automatica', '/log/recojos', '/log/red', '/log/red/simular', '/log/red/tramos', '/log/red/transportistas', '/log/red/transportistas/{transportista}/interlinea', '/log/convenios', '/log/convenios/envios', '/log/convenios/envios/{envio}/aceptar', '/log/lecturas', '/log/contenedores', '/log/contenedores/{contenedor}/piezas', '/log/despachos', '/log/despachos/transbordo', '/log/rutas', '/log/rutas/planificacion', '/log/rutas/optimizar', '/log/rutas/publicar', '/log/inventarios', '/log/inventarios/{inventario}/lecturas', '/log/guias/buscar', '/log/devoluciones', '/log/devoluciones/custodia', '/log/reclamos/tablero', '/log/repeso/ajustes', '/log/guias/{guia}', '/log/cambios', '/log/recepciones/{numero}', '/log/recepciones/{numero}/recibir-todo', '/log/recepciones/{numero}/conteo', '/log/recepciones/{numero}/muestra/verificar', '/log/recepciones/{numero}/muestra/cerrar', '/log/recepciones/{numero}/estantes', '/log/despachos/{despacho}/conteo', '/log/despachos/{despacho}/automaticos', '/log/guias/{guia}/rotulos', '/log/importaciones', '/log/importaciones/plantilla', '/log/importaciones/foto', '/log/importaciones/{importacion}/foto', '/log/importaciones/{importacion}', '/log/importaciones/{importacion}/filas/{fila}', '/log/importaciones/{importacion}/confirmar', '/log/bultos-sin-guia', '/log/bultos-sin-guia/{bulto}/regularizar', '/log/bultos-sin-guia/{bulto}/etiqueta',
            '/excepciones', '/admin/zonas', '/admin/reclamos', '/admin/clientes/horarios-especiales',
        ] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageLOG");
        }
        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#^/(cli|merchant|mostrador|caja|facturas|admin/(empresa|usuarios|tarifarios))#', $path, "{$path} no es de StageLOG");
        }
        $this->assertSame([['bearer' => []]], $this->documento()['security']);
    }
}
