<?php

namespace Tests\Feature\OpenApi;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Tests\TestCase;

/**
 * Contrato OpenAPI de StageADMIN (`storage/openapi/stageadmin-api.json`, `composer openapi:export`):
 * que cubra cada módulo, que no se cuelen rutas de otras apps, que declare el token Bearer y que
 * los endpoints de escritura principales documenten su body (Scramble no los infiere cuando la
 * validación vive fuera del método: ahí van `#[BodyParameter]`).
 */
class StageAdminContractTest extends TestCase
{
    private static ?array $documento = null;

    private function documento(): array
    {
        // Generar el documento (inferencia de tipos de Scramble) pasa los 128 MB por defecto cuando corre
        // al final de una tanda larga de tests -- solo, alcanza; dentro de la suite, no.
        ini_set('memory_limit', '512M');

        return self::$documento ??= app(Generator::class)(Scramble::getGeneratorConfig('stageadmin'));
    }

    public function test_cubre_todos_los_modulos_y_nada_ajeno(): void
    {
        $paths = array_keys($this->documento()['paths']);

        foreach ([
            '/login', '/me', '/password',
            '/admin/tablero', '/admin/comunicados', '/admin/puesta-en-marcha', '/admin/tarifas-seguro', '/admin/zonas', '/admin/reportes', '/admin/empresa', '/admin/sucursales', '/admin/usuarios', '/admin/personal', '/admin/vehiculos',
            '/admin/servicios', '/admin/servicios/categorias-contenido', '/admin/marca', '/admin/marca/publicar', '/admin/sitio', '/admin/sitio/banners', '/admin/sitio/paginas', '/admin/sitio/preguntas', '/admin/mensajes', '/admin/mensajes/{mensaje}', '/admin/cupones', '/admin/cupones/lotes', '/admin/stickers/lotes', '/admin/talonarios', '/admin/talonarios/propuesta', '/admin/talonarios/{talonario}/pdf', '/admin/talonarios/indicador', '/admin/agencias', '/admin/agencias/reporte', '/admin/agencias/{sucursal}/comisiones', '/admin/stickers/lotes/{lote}/recibir', '/admin/stickers/rollos', '/admin/stickers/rollos/{rollo}/asignar', '/admin/stickers/consumo', '/admin/activos', '/admin/activos/{activo}', '/admin/activos/{activo}/asignar', '/admin/activos/indicador', '/admin/cupones/{cupon}', '/admin/cupones/{cupon}/anular', '/admin/cupones/usos/{uso}/anular', '/admin/cupones/lotes/{lote}/vales', '/admin/mensajes/{mensaje}/responder', '/admin/tarifarios', '/admin/recargos', '/admin/clientes', '/admin/reglas-excepcion',
            '/admin/numeracion', '/admin/almacenes', '/admin/plantillas',
            '/mostrador/admisiones', '/mostrador/retiros', '/caja/dia', '/facturas', '/liquidaciones-cod', '/cuentas-corrientes',
            '/excepciones', '/excepciones/{excepcion}/resolver', '/admin/reglas-excepcion/evaluar',
            '/admin/roles', '/admin/permisos', '/admin/dispositivos', '/dispositivos', '/dispositivos/numeracion',
            '/admin/empresa/integraciones', '/admin/empresa/integraciones/{integracion}/probar', '/admin/empresa/integraciones/qr',
            '/admin/flota/alertas', '/admin/clientes/horarios-especiales', '/admin/clientes/solicitudes-servicio', '/admin/reclamos', '/admin/reclamos/{reclamo}/aprobar', '/admin/vehiculos/{vehiculo}/mantenimientos', '/admin/vehiculos/{vehiculo}/documentos',
        ] as $esperado) {
            $this->assertContains($esperado, $paths, "Falta {$esperado} en el contrato de StageADMIN");
        }

        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression('#^/(merchant|webhooks|public|destinatario|shipments|manifests|settlements)#', $path, "{$path} no es de StageADMIN");
        }
    }

    public function test_declara_bearer_y_login_sin_token(): void
    {
        $doc = $this->documento();

        $this->assertSame([['bearer' => []]], $doc['security']);
        $this->assertSame('bearer', $doc['components']['securitySchemes']['bearer']['scheme']);
        $this->assertSame([], $doc['paths']['/login']['post']['security']);
    }

    public function test_los_endpoints_de_escritura_documentan_su_body(): void
    {
        $paths = $this->documento()['paths'];
        $conBody = [
            ['post', '/mostrador/admisiones', ['cliente_id', 'servicio_id', 'destinatario', 'piezas', 'modalidad_pago', 'cobro']],
            ['post', '/mostrador/cotizar', ['cliente_id', 'piezas']],
            ['post', '/admin/sucursales', ['abreviatura', 'ciudad_id', 'horarios']],
            ['post', '/admin/clientes', ['tipo_persona', 'nombre']],
            ['post', '/admin/vehiculos', ['placa', 'capacidad_kg']],
            ['put', '/admin/tarifarios/{tarifario}/rutas/{origen}/{destino}', ['filas']],
            ['put', '/admin/plantillas/{evento}', ['cuerpo', 'estado_meta']],
            ['post', '/caja/jornadas/{jornada}/arquear', ['importe_entregado', 'denominaciones']],
            ['post', '/admin/usuarios', ['email', 'role']],
            ['post', '/admin/recargos', ['codigo', 'tipo', 'valor']],
        ];

        foreach ($conBody as [$metodo, $path, $campos]) {
            $schema = $paths[$path][$metodo]['requestBody']['content']['application/json']['schema'] ?? null;
            $this->assertNotNull($schema, strtoupper($metodo)." {$path} sin body documentado");
            foreach ($campos as $campo) {
                $this->assertArrayHasKey($campo, $schema['properties'] ?? [], strtoupper($metodo)." {$path}: falta '{$campo}'");
            }
        }
    }
}
