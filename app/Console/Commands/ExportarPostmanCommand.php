<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Colección Postman de una API (StageADMIN o StageCLI) generada desde su contrato OpenAPI
 * (`storage/openapi/{api}-api.json`, `composer openapi:export`), para que no se desactualice a mano:
 *
 * - una carpeta por módulo (tags del contrato, ADM-01 a ADM-21), bodies de ejemplo armados desde
 *   los esquemas, parámetros de ruta y de query (los opcionales, desactivados);
 * - auth Bearer `{{token}}` a nivel colección; el login sin auth y con un script que guarda el token
 *   en el entorno (StageADMIN: `POST /login`; StageCLI: `POST /cli/acceso/codigo` guarda la
 *   `solicitud` y `POST /cli/acceso` o `/cli/registro/verificar`, el token);
 * - entorno "local" con `baseUrl` (empresa-demo), las credenciales de prueba y `token`.
 */
class ExportarPostmanCommand extends Command
{
    protected $signature = 'postman:exportar
        {api=stageadmin : stageadmin o stagecli}
        {--contrato= : Contrato OpenAPI de origen (por defecto storage/openapi/{api}-api.json)}
        {--salida=docs/postman : Carpeta destino}
        {--base-url=http://empresa-demo.courier-saas.test:8000/api : baseUrl del entorno local}';

    protected $description = 'Genera la colección y el entorno de Postman de StageADMIN o StageCLI desde su contrato OpenAPI.';

    /** Por API: nombre, cómo empezar y las variables de prueba del entorno (null = secreta, vacía). */
    private const APIS = [
        'stageadmin' => [
            'nombre' => 'StageADMIN',
            'inicio' => 'Primero ejecutá **Autenticación → Login**: guarda el token en el entorno.',
            'variables' => ['email' => 'admin@empresa-demo.test', 'password' => null],
        ],
        'stageair' => [
            'nombre' => 'StageAIR',
            'inicio' => 'Primero ejecutá **Autenticación → Login** con un agente de carga aérea (o admin): guarda el token.',
            'variables' => ['email' => 'admin@empresa-demo.test', 'password' => null, 'sucursal_id' => '1'],
        ],
        'stageweb' => [
            'nombre' => 'StageWEB',
            'inicio' => 'Sin login: cada request va directo al dominio de la empresa.',
            'variables' => [],
        ],
        'stagebox' => [
            'nombre' => 'StageBOX',
            'inicio' => 'Primero ejecutá **Autenticación → Login** con un operador de casillero (o admin): guarda el token.',
            'variables' => ['email' => 'admin@empresa-demo.test', 'password' => null, 'sucursal_id' => '1'],
        ],
        'stagemessenger' => [
            'nombre' => 'StageMESSENGER',
            'inicio' => 'Primero ejecutá **Autenticación → Login** con un mensajero (con `dispositivo`): guarda el token. En cada request va el header `X-Dispositivo`.',
            'variables' => ['email' => 'mensajero@empresa-demo.test', 'password' => null, 'dispositivo' => ''],
        ],
        'stagelog' => [
            'nombre' => 'StageLOG',
            'inicio' => 'Primero ejecutá **Autenticación → Login** con un usuario de operación (supervisor, despachador o admin): guarda el token.',
            'variables' => ['email' => 'admin@empresa-demo.test', 'password' => null, 'sucursal_id' => '1'],
        ],
        'stagecli' => [
            'nombre' => 'StageCLI',
            'inicio' => 'Primero ejecutá **Ingreso y registro → Acceso · Codigo** (guarda la `solicitud`), poné en `codigo` el que llegó por WhatsApp (con el driver `log`, está en el log de Laravel) y ejecutá **Acceso**: guarda el token.',
            'variables' => ['carnet' => '6543210', 'celular' => '71234567', 'solicitud' => '', 'codigo' => ''],
        ],
    ];

    private string $api = 'stageadmin';

    private const ACCIONES = [
        'index' => 'Listar', 'store' => 'Crear', 'show' => 'Ver', 'update' => 'Editar', 'destroy' => 'Eliminar',
    ];

    private array $doc = [];

    /** Bodies realistas para los endpoints principales (el resto sale del esquema). */
    private function ejemplosManuales(): array
    {
        $hoy = now()->toDateString();

        return [
            'POST /cli/acceso/codigo' => ['tipo' => 'PERSONA', 'carnet' => '{{carnet}}', 'celular' => '{{celular}}'],
            'POST /cli/acceso' => ['solicitud' => '{{solicitud}}', 'codigo' => '{{codigo}}', 'recordar' => true, 'equipo' => 'Postman'],
            'POST /cli/registro' => ['tipo' => 'PERSONA', 'nombre' => 'Marco Quispe', 'carnet' => '{{carnet}}', 'celular' => '{{celular}}', 'email' => 'marco@email.com', 'acepta_terminos' => true],
            'POST /cli/registro/verificar' => ['solicitud' => '{{solicitud}}', 'codigo' => '{{codigo}}', 'recordar' => true, 'equipo' => 'Postman'],
            'POST /mostrador/admisiones' => [
                'cliente_id' => 1, 'servicio_id' => 1, 'ciudad_destino_id' => 2,
                'destinatario' => ['nombre' => 'Pedro Mamani', 'celular' => '76543210', 'documento' => '998877', 'direccion' => 'Calle 1 #23, Sopocachi'],
                'piezas' => [['peso_kg' => 2.5, 'largo_cm' => 30, 'ancho_cm' => 20, 'alto_cm' => 15, 'tipo_embalaje' => 'CAJA'], ['peso_kg' => 0.3, 'tipo_embalaje' => 'SOBRE']],
                'modalidad_pago' => 'PREPAGO',
                'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100],
                'factura' => ['nit_ci' => '1020304', 'razon_social' => 'Cliente SRL'],
            ],
            'POST /mostrador/cotizar' => [
                'cliente_id' => 1, 'servicio_id' => 1, 'ciudad_destino_id' => 2,
                'destinatario' => ['nombre' => 'Pedro Mamani', 'celular' => '76543210', 'direccion' => 'Calle 1 #23'],
                'piezas' => [['peso_kg' => 2.5]], 'modalidad_pago' => 'PREPAGO',
            ],
            'POST /mostrador/clientes' => ['tipo_persona' => 'NATURAL', 'nombre' => 'Lucía Rojas', 'celular' => '71112222', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667'],
            'POST /mostrador/retiros/{guia}/entregar' => [
                'receptor_nombre' => 'Pedro Mamani', 'receptor_doc' => '998877', 'piezas' => ['EMP-00000001-1/1'],
                'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50], 'enviar_constancia' => true,
            ],
            'POST /mostrador/caja/cerrar' => ['importe_entregado' => 350, 'observaciones' => 'Cierre de turno mañana'],
            'PATCH /admin/empresa' => [
                'nombre' => 'Courier Andino', 'color_primario' => '#0F4C81',
                'datos' => ['razon_social' => 'Courier Andino S.R.L.', 'nit' => '1020304050'],
                'operacion' => ['intentos_max_entrega' => 3, 'hora_corte_recojos' => '17:00'],
                'cod' => ['comision_pct' => 5, 'comision_minima' => 8],
            ],
            'POST /admin/servicios' => ['codigo' => 'EXP', 'nombre' => 'Express 24h', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 3],
            'POST /admin/tarifarios' => ['nombre' => 'General 2026', 'servicio_id' => 1, 'metodo' => 'MATRIZ', 'vigente_desde' => $hoy],
            'POST /admin/sucursales' => [
                'abreviatura' => 'SCZ1', 'nombre' => 'Santa Cruz Centro', 'tipo' => 'OFICINA', 'ciudad_id' => 1, 'direccion' => 'Av. Cañoto 123',
                'telefono' => '33445566', 'lat' => -17.7833, 'lng' => -63.1821,
                'horarios' => [['dia_semana' => 1, 'desde' => '08:00', 'hasta' => '12:30'], ['dia_semana' => 1, 'desde' => '14:30', 'hasta' => '19:00']],
            ],
            'POST /admin/usuarios' => ['name' => 'Rosa Cajera', 'email' => 'rosa@empresa.test', 'role' => 'cajero', 'roles_adicionales' => ['operador', ['codigo' => 'cajero', 'sucursal_id' => 1]], 'sucursal_ids' => [1]],
            'POST /admin/clientes' => [
                'tipo_persona' => 'CORPORATIVO', 'nombre' => 'Importadora Sol', 'razon_social' => 'Importadora Sol SRL', 'nit' => '1020304050',
                'celular' => '70011122', 'modalidad_pago' => 'CREDITO', 'tipo_cliente_id' => 1, 'limite_credito' => 5000, 'dias_credito' => 30,
            ],
            'POST /admin/vehiculos' => ['placa' => '1234ABC', 'tipo_transporte' => 'FURGON', 'sucursal_id' => 1, 'capacidad_kg' => 1200, 'caja_largo_cm' => 150, 'caja_ancho_cm' => 120, 'caja_alto_cm' => 100],
            'PUT /admin/tarifarios/{tarifario}/rutas/{origen}/{destino}' => ['filas' => [
                ['desde' => 0, 'hasta' => 5, 'base' => 25, 'adicional' => 0], ['desde' => 5, 'hasta' => null, 'base' => 30, 'adicional' => 4],
            ]],
            'PUT /admin/tarifarios/{tarifario}/tramos' => ['filas' => [
                ['desde' => 0, 'hasta' => 10, 'base' => 10, 'por_km' => 1, 'por_kg' => 0, 'peso_minimo' => 1],
                ['desde' => 10, 'hasta' => null, 'base' => 15, 'por_km' => 0.5, 'por_kg' => 0, 'peso_minimo' => 1],
            ]],
            'POST /admin/recargos' => ['codigo' => 'PESADO', 'nombre' => 'Carga pesada', 'tipo' => 'PORCENTAJE', 'valor' => 10, 'condicion' => ['peso_kg_mayor' => 20]],
            'PUT /admin/plantillas/{evento}' => [
                'cuerpo' => 'Hola {nombre}, tu envío {guia} está en camino. Seguilo acá: {enlace}',
                'plantilla_ext' => 'guia_en_camino', 'estado_meta' => 'APROBADA', 'activa' => true,
                'botones' => [['tipo' => 'URL', 'texto' => 'Ver envío', 'url' => 'https://empresa.courier-saas.test/?guia={{1}}']],
            ],
            'POST /admin/vehiculos/{vehiculo}/mantenimientos' => [
                'tipo' => 'PREVENTIVO', 'descripcion' => 'Cambio de aceite y filtros', 'fecha' => $hoy, 'km' => 10000,
                'costo' => 250, 'taller' => 'Taller Sur', 'proximo_km' => 15000, 'proxima_fecha' => now()->addMonths(3)->toDateString(),
            ],
            'POST /admin/vehiculos/{vehiculo}/documentos' => ['tipo' => 'SOAT', 'numero' => 'SOAT-2026-0001', 'emitido_en' => $hoy, 'vence_en' => now()->addYear()->toDateString()],
            'POST /admin/roles' => [
                'codigo' => 'supervisor_log', 'nombre' => 'Supervisor de operaciones', 'descripcion' => 'Bandeja de excepciones y usuarios',
                'permisos' => ['guia.ver', 'excepcion.gestionar', 'usuario.gestionar'],
            ],
            'PATCH /admin/roles/{rol}' => ['permisos' => ['guia.ver', 'mostrador.atender', 'caja.gestionar', 'cuenta_corriente.gestionar', 'liquidacion.gestionar']],
            'POST /dispositivos' => ['identificador' => 'android-7f3a9c21e0b4', 'modelo' => 'Samsung A14', 'plataforma' => 'android', 'version_app' => '1.4.0', 'token_push' => 'fcm-token'],
            'POST /admin/dispositivos/{dispositivo}/revocar' => ['motivo' => 'Celular robado'],
            'POST /admin/reglas-excepcion' => [
                'codigo' => 'SIN-LECT-12', 'tipo' => 'SIN_LECTURA', 'descripcion' => 'Pieza en almacén destino sin lectura en 12 h',
                'severidad' => 'MEDIA', 'rol_notificar' => 'despachador', 'parametros' => ['horas' => 12, 'estados' => ['ALD']],
            ],
            'POST /excepciones' => ['tipo' => 'DANO', 'severidad' => 'MEDIA', 'codigo_pieza' => 'EMP-00000001-1/1', 'detalle' => 'Caja aplastada en el mostrador'],
            'PATCH /excepciones/{excepcion}' => ['responsable_id' => 2],
            'POST /excepciones/{excepcion}/notas' => ['texto' => 'Buscando en el estante B'],
            'POST /excepciones/{excepcion}/resolver' => ['resolucion' => 'ENCONTRADA', 'comentario' => 'Estaba mal ubicada en B-03'],
            'POST /admin/numeracion' => ['tipo' => 'GUIA', 'sucursal_id' => 1, 'desde' => 100000000, 'hasta' => 199999999],
            'POST /caja/jornadas/{jornada}/arquear' => ['importe_entregado' => 300, 'denominaciones' => ['200' => 1, '50' => 1, '20' => 2, '10' => 1]],
            'POST /caja/arqueos/{arqueo}/confirmar' => ['importe_contado' => 150, 'observaciones' => 'Contado en caja'],
            'POST /cuentas-corrientes/{cliente}/abonos' => ['importe' => 500, 'medio' => 'TRANSFERENCIA', 'referencia' => 'TR-000123'],
            'POST /cuentas-corrientes/cortes' => ['periodo' => now()->subMonthNoOverflow()->format('Y-m')],
            'POST /liquidaciones-cod' => ['cliente_id' => 1, 'desde' => now()->subDays(7)->toDateString(), 'hasta' => $hoy],
            'POST /liquidaciones-cod/{liquidacion}/pagar' => ['medio' => 'TRANSFERENCIA', 'comprobante' => 'BNB-55021'],
            'POST /admin/reportes/programados' => ['reporte' => 'ventas-por-cliente', 'formato' => 'xlsx', 'frecuencia' => 'MENSUAL', 'dia' => 5, 'destinatarios' => ['gerencia@empresa.test']],
            'POST /password' => ['actual' => 'ContraseñaTemporal', 'nueva' => 'MiClaveNueva2026', 'nueva_confirmation' => 'MiClaveNueva2026'],
        ];
    }

    public function handle(): int
    {
        $this->api = (string) $this->argument('api');
        if (! isset(self::APIS[$this->api])) {
            $this->error('API desconocida: usá '.implode(' o ', array_keys(self::APIS)).'.');

            return self::FAILURE;
        }
        $conf = self::APIS[$this->api];
        // `--contrato` puede venir relativo al proyecto o absoluto (así lo pasa `api:contratos`).
        $contrato = $this->option('contrato') ?: "storage/openapi/{$this->api}-api.json";
        $ruta = preg_match('#^([A-Za-z]:)?[\\\\/]#', $contrato) ? $contrato : base_path($contrato);
        if (! is_file($ruta)) {
            $this->error("No existe {$ruta}: corré primero `composer openapi:export`.");

            return self::FAILURE;
        }
        $this->doc = json_decode(file_get_contents($ruta), true, flags: JSON_THROW_ON_ERROR);

        $carpetas = [];
        foreach ($this->doc['paths'] as $path => $metodos) {
            foreach ($metodos as $metodo => $op) {
                if (! in_array($metodo, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $carpetas[$op['tags'][0] ?? 'Otros'][] = $this->request($path, $metodo, $op);
            }
        }

        $orden = collect($this->doc['tags'] ?? [])->pluck('name')->flip();
        uksort($carpetas, fn ($a, $b) => ($orden[$a] ?? PHP_INT_MAX) <=> ($orden[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        $coleccion = [
            'info' => [
                'name' => "{$conf['nombre']} API",
                '_postman_id' => (string) Str::uuid(),
                'description' => ($this->doc['info']['description'] ?? '')."\n\nGenerada con `php artisan postman:exportar {$this->api}` desde `storage/openapi/{$this->api}-api.json`. {$conf['inicio']}",
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'auth' => ['type' => 'bearer', 'bearer' => [['key' => 'token', 'value' => '{{token}}', 'type' => 'string']]],
            'variable' => [['key' => 'baseUrl', 'value' => $this->option('base-url')]],
            'item' => collect($carpetas)->map(fn ($items, $nombre) => ['name' => $nombre, 'item' => $items])->values()->all(),
        ];

        $entorno = [
            'id' => (string) Str::uuid(),
            'name' => "{$conf['nombre']} local (empresa-demo)",
            'values' => [
                ['key' => 'baseUrl', 'value' => $this->option('base-url'), 'type' => 'default', 'enabled' => true],
                ...collect($conf['variables'])->map(fn ($v, $k) => ['key' => $k, 'value' => (string) $v, 'type' => $v === null ? 'secret' : 'default', 'enabled' => true])->values(),
                ['key' => 'token', 'value' => '', 'type' => 'secret', 'enabled' => true],
            ],
            '_postman_variable_scope' => 'environment',
        ];

        $dir = base_path($this->option('salida'));
        @mkdir($dir, 0775, true);
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        file_put_contents("{$dir}/{$conf['nombre']}.postman_collection.json", json_encode($coleccion, $flags)."\n");
        file_put_contents("{$dir}/{$conf['nombre']}-local.postman_environment.json", json_encode($entorno, $flags)."\n");

        $total = array_sum(array_map('count', $carpetas));
        $this->info("Colección: {$total} requests en ".count($carpetas)." carpetas → {$this->option('salida')}/");

        return self::SUCCESS;
    }

    private function request(string $path, string $metodo, array $op): array
    {
        $segmentos = array_values(array_filter(explode('/', $path)));
        $pathParams = collect($op['parameters'] ?? [])->where('in', 'path');
        $queryParams = collect($op['parameters'] ?? [])->where('in', 'query');

        // Los obligatorios van activos y con un valor de ejemplo (en la URL y en la lista); los opcionales, desactivados.
        // Algunos son obligatorios "según el caso" (documento si no hay celular; sucursal si el usuario no
        // tiene una asignada): van activos con un valor útil.
        $condicionales = [
            'GET /mostrador/clientes' => ['documento' => '4455667'],
            'GET /mostrador/caja' => ['sucursal_id' => '1'],
            'GET /mostrador/retiros' => ['sucursal_id' => '1'],
        ][strtoupper($metodo).' '.$path] ?? [];
        $query = $queryParams->map(fn ($p) => [
            'key' => $p['name'],
            'value' => $condicionales[$p['name']] ?? $this->valorQuery($this->ejemplo($p['schema'] ?? [], $p['name'])),
            'description' => $p['description'] ?? null,
            'disabled' => ! (($p['required'] ?? false) || isset($condicionales[$p['name']])),
        ])->values();
        $activos = $query->where('disabled', false);

        $request = [
            'method' => strtoupper($metodo),
            'header' => [['key' => 'Accept', 'value' => 'application/json']],
            'url' => [
                'raw' => '{{baseUrl}}'.preg_replace('/\{(\w+)\}/', ':$1', $path)
                    .($activos->isNotEmpty() ? '?'.$activos->map(fn ($q) => "{$q['key']}={$q['value']}")->implode('&') : ''),
                'host' => ['{{baseUrl}}'],
                'path' => array_map(fn ($s) => preg_replace('/^\{(\w+)\}$/', ':$1', $s), $segmentos),
                'variable' => $pathParams->map(fn ($p) => ['key' => $p['name'], 'value' => '1', 'description' => $p['description'] ?? null])->values()->all(),
                'query' => $query->all(),
            ],
            'description' => $op['description'] ?? null,
        ];

        $esquema = $op['requestBody']['content']['application/json']['schema'] ?? null;
        $manual = $this->ejemplosManuales()[strtoupper($metodo).' '.$path] ?? null;
        if ($esquema || $manual) {
            $request['header'][] = ['key' => 'Content-Type', 'value' => 'application/json'];
            $request['body'] = ['mode' => 'raw', 'options' => ['raw' => ['language' => 'json']],
                'raw' => json_encode($manual ?? $this->ejemploBody($esquema), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }

        // Subida de archivo: multipart, no JSON.
        $archivos = [
            '/admin/empresa/logo' => [['key' => 'logo', 'type' => 'file', 'src' => '', 'description' => 'PNG, JPG o WEBP, hasta 1 MB.']],
            '/admin/marca/archivos/{tipo}' => [['key' => 'archivo', 'type' => 'file', 'src' => '', 'description' => 'PNG o WEBP (fondo del ingreso también JPG); isotipo cuadrado de 512 px o más.']],
            '/admin/sitio/banners' => [['key' => 'titulo', 'type' => 'text', 'value' => 'Envíos navideños'], ['key' => 'imagen', 'type' => 'file', 'src' => '', 'description' => 'PNG, JPG o WEBP, hasta 4 MB.'],
                ['key' => 'boton_texto', 'type' => 'text', 'value' => 'Cotizar'], ['key' => 'boton_enlace', 'type' => 'text', 'value' => '/cotizar']],
            '/admin/sitio/portada' => [['key' => 'imagen', 'type' => 'file', 'src' => '', 'description' => 'Imagen de fondo de la portada (PNG, JPG o WEBP, hasta 4 MB).']],
            '/cli/cargas-masivas' => [['key' => 'archivo', 'type' => 'file', 'src' => '', 'description' => 'La plantilla completa (XLSX o CSV).'],
                ['key' => 'servicio_id', 'type' => 'text', 'value' => '1', 'description' => 'Servicio para las filas que no lo indican.']],
            '/cli/reclamos' => [['key' => 'guia_id', 'type' => 'text', 'value' => '', 'description' => 'La guía (de GET /cli/envios).'],
                ['key' => 'tipo', 'type' => 'text', 'value' => 'DANO', 'description' => 'PERDIDA, DANO, DEMORA, FALTANTE o COBRO.'],
                ['key' => 'descripcion', 'type' => 'text', 'value' => 'Llegó con la caja rota.'],
                ['key' => 'monto_reclamado', 'type' => 'text', 'value' => '100'],
                ['key' => 'fotos[]', 'type' => 'file', 'src' => '', 'description' => 'Al menos una para daño.'],
                ['key' => 'documentos[]', 'type' => 'file', 'src' => '', 'disabled' => true]],
            '/cli/reclamos/{reclamo}/mensajes' => [['key' => 'texto', 'type' => 'text', 'value' => 'Adjunto la foto que pidieron.'], ['key' => 'adjuntos[]', 'type' => 'file', 'src' => '', 'disabled' => true]],
            '/admin/reclamos/{reclamo}/mensajes' => [['key' => 'texto', 'type' => 'text', 'value' => 'Mandanos una foto del IMEI, por favor.'], ['key' => 'adjuntos[]', 'type' => 'file', 'src' => '', 'disabled' => true]],
            '/cli/direcciones/{direccion}/adjuntos' => [['key' => 'foto', 'type' => 'file', 'src' => '', 'description' => 'Foto de la fachada.'],
                ['key' => 'audio', 'type' => 'file', 'src' => '', 'description' => 'Nota de voz (hasta 60 s).', 'disabled' => true]],
        ];
        if ($metodo === 'post' && isset($archivos[$path])) {
            $request['header'] = array_values(array_filter($request['header'], fn ($h) => $h['key'] !== 'Content-Type'));
            $request['body'] = ['mode' => 'formdata', 'formdata' => $archivos[$path]];
        }

        $item = ['name' => $this->nombre($op, $metodo, $path), 'request' => $request];

        if (($op['security'] ?? null) === []) {
            $item['request']['auth'] = ['type' => 'noauth'];
        }
        if ($path === '/login' && $metodo === 'post') {
            $item['request']['body']['raw'] = json_encode(['email' => '{{email}}', 'password' => '{{password}}'], JSON_PRETTY_PRINT);
        }
        // Scripts que guardan en el entorno lo que necesita el paso siguiente.
        $guardar = match ($metodo === 'post' ? $path : null) {
            '/login', '/cli/acceso', '/cli/registro/verificar' => 'token',
            '/cli/acceso/codigo', '/cli/registro' => 'solicitud',
            default => null,
        };
        if ($guardar) {
            $item['event'] = [['listen' => 'test', 'script' => ['type' => 'text/javascript', 'exec' => [
                'const body = pm.response.json();',
                "if (body.{$guardar}) { pm.environment.set(\"{$guardar}\", body.{$guardar}); }",
                'pm.test("OK", () => pm.expect(pm.response.code).to.be.oneOf([200, 201]));',
            ]]]];
        }

        return $item;
    }

    /** Body genérico: obligatorios + opcionales simples; los sub-objetos opcionales quedan afuera (suelen ser excluyentes). */
    private function ejemploBody(array $esquema): mixed
    {
        if (isset($esquema['$ref'])) {
            $esquema = data_get($this->doc, str_replace('/', '.', ltrim(Str::after($esquema['$ref'], '#'), '/')), []);
        }
        if (! isset($esquema['properties'])) {
            return $this->ejemplo($esquema);
        }
        $requeridos = $esquema['required'] ?? [];

        return collect($esquema['properties'])
            ->filter(function ($p, $k) use ($requeridos) {
                $tipo = (array) ($p['type'] ?? 'string');

                return in_array($k, $requeridos, true) || ! array_intersect($tipo, ['object', 'array']);
            })
            ->map(fn ($p, $k) => $this->ejemplo($p, $k))
            ->all();
    }

    /** Query string: escalares tal cual; arreglos (ej. ids[]), su primer valor; booleanos como 1/0. */
    private function valorQuery(mixed $v): string
    {
        $v = is_array($v) ? (reset($v) ?: '') : $v;

        return match (true) {
            is_bool($v) => $v ? '1' : '0',
            is_scalar($v) => (string) $v,
            default => '',
        };
    }

    /** "Clientes · Listar", "Mostrador · Admitir", etc. */
    private function nombre(array $op, string $metodo, string $path): string
    {
        $partes = explode('.', Str::after($op['operationId'] ?? '', 'tenant.'));
        if (in_array($partes[0] ?? '', ['admin', 'cli'], true)) {
            array_shift($partes);
        }
        $accion = array_pop($partes) ?: $metodo;
        $recurso = collect($partes)->map(fn ($p) => Str::of($p)->replace('-', ' ')->ucfirst())->implode(' · ');
        $accion = self::ACCIONES[$accion] ?? (string) Str::of($accion)->replace('-', ' ')->ucfirst();

        $nombre = trim(($recurso ? "{$recurso} · " : '').$accion);

        return $nombre !== '' ? $nombre : strtoupper($metodo).' '.$path;
    }

    /** Valor de ejemplo a partir de un esquema JSON Schema / OpenAPI. */
    private function ejemplo(array $s, string $nombre = '', int $nivel = 0): mixed
    {
        if ($nivel > 6) {
            return null;
        }
        if (isset($s['$ref'])) {
            $s = data_get($this->doc, str_replace('/', '.', ltrim(Str::after($s['$ref'], '#'), '/')), []);
        }
        if (array_key_exists('example', $s)) {
            return $s['example'];
        }
        if (! empty($s['enum'])) {
            return $s['enum'][0];
        }
        foreach (['anyOf', 'oneOf'] as $comb) {
            if (! empty($s[$comb])) {
                $no_null = collect($s[$comb])->first(fn ($x) => ($x['type'] ?? null) !== 'null') ?? $s[$comb][0];

                return $this->ejemplo($no_null, $nombre, $nivel + 1);
            }
        }

        $tipo = $s['type'] ?? (isset($s['properties']) ? 'object' : 'string');
        if (is_array($tipo)) {
            $tipo = collect($tipo)->first(fn ($t) => $t !== 'null') ?? 'string';
        }

        return match ($tipo) {
            'object' => isset($s['properties'])
                ? collect($s['properties'])->map(fn ($p, $k) => $this->ejemplo($p, $k, $nivel + 1))->all()
                : (object) [],
            'array' => isset($s['items']) ? [$this->ejemplo($s['items'], Str::singular($nombre), $nivel + 1)] : [],
            'integer' => str_ends_with($nombre, '_id') || $nombre === 'id' ? 1 : (in_array($nombre, ['dia_semana', 'dia'], true) ? 1 : 1),
            'number' => 10.5,
            'boolean' => true,
            default => $this->texto($s, $nombre),
        };
    }

    private function texto(array $s, string $nombre): string
    {
        return match (true) {
            ($s['format'] ?? null) === 'email' || str_contains($nombre, 'email') || $nombre === 'destinatario' => 'usuario@empresa.test',
            ($s['format'] ?? null) === 'date' || in_array($nombre, ['desde', 'hasta', 'vigente_desde', 'vigente_hasta', 'fecha'], true) || str_ends_with($nombre, '_vence') => now()->toDateString(),
            ($s['format'] ?? null) === 'date-time' => now()->toIso8601String(),
            str_starts_with($nombre, 'hora') => '09:00',
            in_array($nombre, ['desde', 'hasta'], true) => '09:00',
            $nombre === 'periodo' => now()->format('Y-m'),
            str_contains($nombre, 'url') => 'https://ejemplo.test/archivo.pdf',
            in_array($nombre, ['celular', 'telefono', 'phone'], true) => '70000000',
            default => $nombre !== '' ? Str::of($nombre)->replace('_', ' ')->ucfirst()->toString() : 'texto',
        };
    }
}
