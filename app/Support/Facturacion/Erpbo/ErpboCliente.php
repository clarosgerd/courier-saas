<?php

namespace App\Support\Facturacion\Erpbo;

use App\Models\IntegracionLog;
use App\Support\Facturacion\FacturadorNoDisponible;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API de ERPbo (facturación electrónica en línea, sector compra-venta), con las
 * credenciales de UNA empresa. Referencia: `docs/Cargov2/DOC-API-EERPBO.pdf`, el OpenAPI real
 * (`docs/Cargov2/erpbo-openapi.json`) y las respuestas de `tests/Fixtures/erpbo`.
 *
 * - `POST /token` → JWT válido 24 h (en caché 23 h por empresa y NIT). El token va como `?token=`.
 *   Si ERPbo responde "token inexistente" (700) se pide otro y se reintenta una vez.
 * - Sin respuesta, timeout o HTTP 5xx → `FacturadorNoDisponible` (la cola reintenta).
 * - Lo demás vuelve como `RespuestaErpbo` (`ok` = TRANSACCION) para que decida quien llama.
 *
 * Cada llamada queda en `integracion_log` cuando hay una empresa activa (sin contraseña ni token).
 */
class ErpboCliente
{
    /**
     * Catálogos de ERPbo: método, endpoint y clave del diccionario `{descripción: código}`.
     * `sectores` es una lista `[{ACTIVIDAD, SUCURSAL (= código de documento sector), DESCRIPCION}]`.
     */
    public const CATALOGOS = [
        'actividades' => ['POST', 'api_consulta_actividades_clientes', 'ACLIENTES'],
        'productos_sin' => ['POST', 'api_consulta_productos_sin', 'PRODSIN'],
        'sucursales' => ['POST', 'api_consulta_sucursales', 'SUCURSALES'],
        'sectores' => ['POST', 'api_consulta_sectores_clientes', null],
        'unidades_medida' => ['GET', 'api_consulta_unidad_medida', 'UMEDIDA'],
        'metodos_pago' => ['GET', 'api_consulta_metodo_pago', 'MPAGO'],
        'documentos_identidad' => ['GET', 'api_consulta_documento_identidad', 'DOCIDEN'],
        'monedas' => ['GET', 'api_consulta_tipo_moneda', 'MONEDAS'],
        'motivos' => ['GET', 'api_consulta_motivos', 'MOTIVOS'],
    ];

    /** @param  array{nit: string, usuario: string, password: string, imeimac: string}  $credenciales */
    public function __construct(private array $credenciales, private string $cacheClave) {}

    public static function deEmpresa(): ?self
    {
        $c = ConfigErpbo::de(tenant());

        return $c ? new self($c, (string) tenant()->getTenantKey()) : null;
    }

    /** @return array{nit: string, usuario: string, password: string, imeimac: string} */
    public function credenciales(): array
    {
        return [
            'nit' => (string) $this->credenciales['nit'], 'usuario' => (string) $this->credenciales['usuario'],
            'password' => (string) $this->credenciales['password'], 'imeimac' => (string) $this->credenciales['imeimac'],
        ];
    }

    /** El nombre que va en el campo `usuario` de cada factura (por defecto, el usuario de ERPbo). */
    public function usuarioFactura(): string
    {
        return (string) (($this->credenciales['usuario_factura'] ?? null) ?: $this->credenciales['usuario']);
    }

    public function nit(): string
    {
        return (string) $this->credenciales['nit'];
    }

    public function token(bool $renovar = false): string
    {
        $clave = "erpbo-token:{$this->cacheClave}:".md5($this->nit().'|'.$this->credenciales['usuario']);
        if (! $renovar && ($t = Cache::get($clave))) {
            return $t;
        }

        $r = $this->enviar('POST', 'token', ['cliente' => $this->credenciales()], 'token');
        $token = $r->datos['TOKEN'] ?? null;
        if (! $r->ok || blank($token)) {
            throw new ErpboError('ERPbo no dio el token de acceso: '.$r->mensaje(), $r);
        }
        Cache::put($clave, $token, now()->addHours(23));

        return $token;
    }

    /** `GET /ping`: responde sin token (versión y modalidad). */
    public function ping(): RespuestaErpbo
    {
        return $this->enviar('GET', 'ping', null, 'ping');
    }

    /**
     * Catálogo normalizado a `[{codigo, descripcion}]` (en `productos_sin` y `sectores`, además
     * `actividad`). En caché 12 h por empresa.
     *
     * @return list<array{codigo: string, descripcion: string, actividad?: string}>
     */
    public function catalogo(string $nombre, bool $fresco = false): array
    {
        [$metodo, $endpoint, $clave] = self::CATALOGOS[$nombre] ?? throw new \InvalidArgumentException("Catálogo de ERPbo desconocido: {$nombre}");
        $cache = "erpbo-catalogo:{$this->cacheClave}:{$this->nit()}:{$nombre}";
        if (! $fresco && ($c = Cache::get($cache)) !== null) {
            return $c;
        }

        $r = $this->llamar($metodo, $endpoint, $metodo === 'POST' ? ['cliente' => ['nit' => $this->nit()]] : null, "catalogo.{$nombre}");
        if (! $r->ok) {
            throw new ErpboError("ERPbo no dio el catálogo {$nombre}: ".$r->mensaje(), $r);
        }
        $items = self::normalizar($nombre, $clave === null ? $r->datos : (array) ($r->datos[$clave] ?? []));
        Cache::put($cache, $items, now()->addHours(12));

        return $items;
    }

    /** Estado de los servicios del SIN (730 = en línea). */
    public function estadoServicios(): RespuestaErpbo
    {
        return $this->llamar('GET', 'api_consulta_estado_servicios', null, 'estado_servicios');
    }

    /** Verifica un NIT en el padrón del SIN: 986 activo, 994 inválido o inexistente. */
    public function consultarNit(string $nitVerificacion, int $sucursal = 0, int $pos = 0): RespuestaErpbo
    {
        return $this->llamar('POST', 'api_consultar_nit', ['cliente' => [
            'nit' => $this->nit(), 'sucursal' => $sucursal, 'pos' => $pos, 'nitVerificacion' => $nitVerificacion,
        ]], 'consultar_nit');
    }

    public function facturar(array $payload, ?int $facturaId = null): RespuestaErpbo
    {
        return $this->llamar('POST', 'api_facturar', $payload, 'facturar', $facturaId);
    }

    public function facturarCreditoDebito(array $payload, ?int $facturaId = null): RespuestaErpbo
    {
        return $this->llamar('POST', 'api_facturar_credito_debito', $payload, 'facturar_credito_debito', $facturaId);
    }

    /**
     * Regulariza una factura manual de contingencia (CAFC): el body de `api_facturar` con `cafc`,
     * `fechaCafc` y `numeroFacturaCafc` (colección de Postman de ERPbo). No está publicado en el
     * entorno de pruebas (404).
     */
    public function facturarCafc(array $payload, ?int $facturaId = null): RespuestaErpbo
    {
        return $this->llamar('POST', 'api_facturar_cafc', $payload, 'facturar_cafc', $facturaId);
    }

    public function verificar(string $cuf, ?int $facturaId = null): RespuestaErpbo
    {
        return $this->llamar('POST', 'api_verifica_factura', ['cliente' => ['nit' => $this->nit(), 'cuf' => $cuf]], 'verificar', $facturaId);
    }

    public function anular(string $cuf, int $codigoMotivo, ?int $facturaId = null, bool $nota = false): RespuestaErpbo
    {
        return $this->llamar('POST', $nota ? 'api_anular_credito_debito' : 'api_anular',
            ['cliente' => ['nit' => $this->nit(), 'cuf' => $cuf, 'codigoMotivo' => $codigoMotivo]], $nota ? 'anular_credito_debito' : 'anular', $facturaId);
    }

    public function revertirAnulacion(string $cuf, ?int $facturaId = null, bool $nota = false): RespuestaErpbo
    {
        return $this->llamar('POST', $nota ? 'api_reversion_credito_debito' : 'api_reversion',
            ['cliente' => ['nit' => $this->nit(), 'cuf' => $cuf]], $nota ? 'reversion_credito_debito' : 'reversion', $facturaId);
    }

    /** Llamada autenticada (`?token=`), con un reintento si el token ya no sirve. */
    public function llamar(string $metodo, string $endpoint, ?array $body, string $operacion, ?int $facturaId = null): RespuestaErpbo
    {
        $r = $this->enviar($metodo, $endpoint, $body, $operacion, $facturaId, $this->token());
        if ($r->codigo === RespuestaErpbo::TOKEN_INVALIDO) {
            $r = $this->enviar($metodo, $endpoint, $body, $operacion, $facturaId, $this->token(renovar: true));
        }

        return $r;
    }

    private function enviar(string $metodo, string $ruta, ?array $body, string $operacion, ?int $facturaId = null, #[\SensitiveParameter] ?string $token = null): RespuestaErpbo
    {
        $inicio = hrtime(true);
        $pedido = $token ? $this->http()->withQueryParameters(['token' => $token]) : $this->http();
        try {
            $http = $metodo === 'GET' ? $pedido->get($ruta) : $pedido->post($ruta, $body ?? []);
        } catch (ConnectionException $e) {
            $this->registrar($operacion, $body, null, $inicio, $facturaId, $e->getMessage());

            throw new FacturadorNoDisponible('sin respuesta de ERPbo ('.mb_substr($e->getMessage(), 0, 150).')', previous: $e);
        }

        $r = RespuestaErpbo::de($http->status(), $http->json());
        $this->registrar($operacion, $body, $r, $inicio, $facturaId);
        if ($http->serverError() || ($r->datos === [] && ! $http->successful())) {
            throw new FacturadorNoDisponible($r->mensaje());
        }

        return $r;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.erpbo.url'), '/'))
            ->acceptJson()->asJson()->timeout((int) config('services.erpbo.timeout', 30))
            ->withOptions(['verify' => (bool) config('services.erpbo.verify_ssl', true)]);
    }

    private function registrar(string $operacion, ?array $body, ?RespuestaErpbo $r, int $inicio, ?int $facturaId, ?string $error = null): void
    {
        if (! tenant()) {
            return;
        }
        IntegracionLog::create([
            'servicio' => 'erpbo', 'operacion' => $operacion, 'factura_id' => $facturaId,
            'ok' => (bool) $r?->ok, 'http_status' => $r?->http, 'codigo' => $r?->codigo !== null ? (string) $r->codigo : null,
            'descripcion' => $error ? 'Sin respuesta: '.mb_substr($error, 0, 500) : ($r?->descripcion ? mb_substr($r->descripcion, 0, 1000) : null),
            'request' => $body ? self::sinSecretos($body) : null,
            'response' => $r ? self::liviana($operacion, $r->datos) : null,
            'ms' => (int) round((hrtime(true) - $inicio) / 1e6),
        ]);
    }

    /** El body sin la contraseña de ERPbo. */
    public static function sinSecretos(array $body): array
    {
        array_walk_recursive($body, function (&$v, $k) {
            if ($k === 'password') {
                $v = '***';
            }
        });

        return $body;
    }

    /** La respuesta sin el XML (pesa varios KB y queda en la factura) ni el token; catálogos, resumidos. */
    private static function liviana(string $operacion, array $datos): array
    {
        $datos = self::sinSecretos($datos);
        if (isset($datos['TOKEN'])) {
            $datos['TOKEN'] = '***';
        }
        if (isset($datos['factura_xml_base64'])) {
            $datos['factura_xml_base64'] = '['.strlen((string) $datos['factura_xml_base64']).' bytes]';
        }

        return str_starts_with($operacion, 'catalogo.') ? ['items' => count($datos, COUNT_RECURSIVE)] : $datos;
    }

    /** @return list<array{codigo: string, descripcion: string, actividad?: string}> */
    private static function normalizar(string $nombre, array $crudo): array
    {
        if ($nombre === 'sectores') {
            return collect($crudo)->map(fn ($s) => [
                'codigo' => (string) ($s['SUCURSAL'] ?? ''), 'descripcion' => (string) ($s['DESCRIPCION'] ?? ''), 'actividad' => (string) ($s['ACTIVIDAD'] ?? ''),
            ])->values()->all();
        }

        return collect($crudo)->map(function ($codigo, $descripcion) use ($nombre) {
            $item = ['codigo' => (string) $codigo, 'descripcion' => trim((string) $descripcion)];
            if ($nombre === 'productos_sin') {
                [$cod, $actividad] = array_pad(explode('|', (string) $codigo, 2), 2, '');
                // "474110-CONSOLAS DE VIDEOJUEGOS": la actividad ya va aparte.
                $item = ['codigo' => $cod, 'descripcion' => trim(preg_replace('/^\d+-/', '', $item['descripcion'])), 'actividad' => $actividad];
            }

            return $item;
        })->sortBy('descripcion', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }
}
