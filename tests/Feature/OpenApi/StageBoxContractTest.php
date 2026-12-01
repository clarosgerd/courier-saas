<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/** Contrato OpenAPI de StageBOX (`storage/openapi/stagebox-api.json`): el casillero internacional. */
class StageBoxContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stagebox'));
    }

    public function test_rutas_de_stagebox(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach (['/login', '/me', '/box/tablero', '/box/casilleros', '/box/casilleros/{casillero}', '/box/tarifas', '/box/tarifas/{tarifa}', '/box/tipo-cambio', '/box/cotizar', '/box/recepcion', '/box/recepcion/buscar', '/box/recepcion/{paquete}/sticker', '/box/sin-identificar', '/box/sin-identificar/{paquete}/asignar', '/box/embarques', '/box/embarques/{embarque}', '/box/embarques/{embarque}/paquetes', '/box/embarques/{embarque}/avanzar', '/box/embarques/{embarque}/manifiesto', '/box/embarques/{embarque}/anular', '/box/sin-identificar/{paquete}/posibles', '/box/sin-identificar/{paquete}/devolver', '/box/llegadas', '/box/llegadas/{embarque}/recibir-todo', '/box/llegadas/{embarque}/lecturas', '/box/entregas', '/box/entregas/{paquete}', '/box/entregas/{paquete}/domicilio', '/box/interior', '/box/interior/{envio}', '/box/interior/convenios', '/box/entregas/{paquete}/qr'] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageBOX");
        }
        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#^/(cli|log/|admin|mensajero|merchant|mostrador|air)#', $path, "{$path} no es de StageBOX");
        }
        $this->assertSame([['bearer' => []]], $this->documento()['security']);
    }
}
