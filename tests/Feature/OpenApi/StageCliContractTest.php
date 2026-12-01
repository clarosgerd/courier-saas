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

        foreach (['/cli/acceso/codigo', '/cli/acceso', '/cli/registro', '/cli/registro/verificar', '/cli/me', '/cli/logout',
            '/cli/catalogos', '/cli/zonas/ubicar', '/cli/cotizar', '/cli/recojo/opciones', '/cli/envios', '/cli/envios/validar',
            '/cli/envios/{guia}/qr', '/cli/envios/{guia}/etiquetas', '/cli/envios/{guia}/guia-electronica',
            '/cli/inicio', '/cli/envios/exportar', '/cli/envios/{guia}', '/cli/envios/{guia}/anular', '/cli/recojos', '/cli/recojos/{recojo}/horario-especial',
            '/cli/pagos', '/cli/facturas', '/cli/estado-cuenta', '/cli/estado-cuenta/qr', '/cli/cupones', '/cli/cupones/validar', '/cli/perfil', '/cli/perfil/celular', '/cli/usuarios',
            '/cli/notificaciones', '/cli/sesiones', '/cli/sesiones/cerrar-otras', '/cli/servicios', '/cli/servicios/solicitudes',
            '/cli/cargas-masivas', '/cli/cargas-masivas/plantilla', '/cli/cargas-masivas/{carga}/filas/{fila}', '/cli/cargas-masivas/{carga}/confirmar', '/cli/cargas-masivas/{carga}/etiquetas', '/cli/cargas-masivas/{carga}/qr',
            '/cli/reclamos', '/cli/reclamos/{reclamo}', '/cli/reclamos/{reclamo}/mensajes', '/cli/envios/{guia}/devolucion', '/cli/envios/{guia}/enviar-enlace',
            '/cli/integraciones', '/cli/integraciones/api-keys', '/cli/integraciones/webhook', '/cli/direcciones', '/cli/casillero', '/cli/casillero/prealertas', '/cli/casillero/paquetes', '/cli/casillero/paquetes/{paquete}', '/cli/casillero/paquetes/{paquete}/pagar', '/cli/casillero/cotizar', '/cli/direcciones/{direccion}/adjuntos', '/cli/destinatarios',
            '/cli/destinatarios/{destinatario}/direcciones'] as $esperado) {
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

        foreach (['/cli/envios' => ['entrega_courier', 'recojo', 'destinatario', 'entrega', 'piezas', 'servicio_id', 'pago'], '/cli/cotizar' => ['origen', 'destino', 'piezas', 'seguro'], '/cli/direcciones' => ['ciudad_id', 'calle', 'lat', 'lng', 'horario_recepcion'], '/cli/destinatarios' => ['nombre', 'celular', 'direcciones']] as $path => $campos) {
            $body = $doc['paths'][$path]['post']['requestBody']['content']['application/json']['schema']['properties'] ?? [];
            foreach ($campos as $campo) {
                $this->assertArrayHasKey($campo, $body, "POST {$path}: falta '{$campo}'");
            }
        }

        $registro = $doc['paths']['/cli/registro']['post']['requestBody']['content']['application/json']['schema']['properties'];
        foreach (['tipo', 'nombre', 'carnet', 'razon_social', 'nit', 'nombre_administrador', 'celular', 'email', 'acepta_terminos'] as $campo) {
            $this->assertArrayHasKey($campo, $registro, "POST /cli/registro: falta '{$campo}'");
        }
    }
}
