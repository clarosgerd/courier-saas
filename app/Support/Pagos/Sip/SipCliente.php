<?php

namespace App\Support\Pagos\Sip;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cliente del servicio SIP de MC4 ("Especificación de Servicios SIP v1.2.7"), con las credenciales
 * de UNA empresa (cada courier cobra en su propia cuenta):
 *
 * - `POST {auth}/generarToken` (header `apikey`) → JWT; se guarda en caché hasta 60 s antes de su
 *   `exp`, por empresa y usuario.
 * - `POST {api}/generaQr`, `inhabilitarPago`, `estadoTransaccion` (headers `apikeyServicio` y
 *   `Authorization: Bearer`). Si responde 401 se renueva el token y se reintenta una vez.
 *
 * Éxito: `codigo` "OK" en el token y "0000" en el resto; cualquier otra cosa es `SipError`.
 * Basado en la integración de elascenso/event (sip-payment-integration).
 */
class SipCliente
{
    /** @param  array{username: string, password: string, apikey: string, apikey_servicio: string}  $credenciales */
    public function __construct(private array $credenciales, private string $cacheClave) {}

    public function token(bool $renovar = false): string
    {
        $clave = "sip-token:{$this->cacheClave}:".md5($this->credenciales['username']);
        if (! $renovar && ($t = Cache::get($clave))) {
            return $t;
        }

        $r = $this->http()->withHeaders(['apikey' => $this->credenciales['apikey']])
            ->post($this->url('auth_url', 'generarToken'), ['username' => $this->credenciales['username'], 'password' => $this->credenciales['password']]);
        $json = $r->json();
        if (! $r->successful() || ($json['codigo'] ?? null) !== 'OK' || blank($json['objeto']['token'] ?? null)) {
            throw new SipError('SIP no dio el token de acceso: '.($json['mensaje'] ?? "HTTP {$r->status()}"), $json['codigo'] ?? null);
        }
        $token = trim((string) $json['objeto']['token']);
        $vence = self::vencimiento($token) ?? time() + 3600;
        Cache::put($clave, $token, max(60, $vence - time() - 60));

        return $token;
    }

    /**
     * 2.2 Generar el QR. `alias` identifica el cobro (≤ 50), `glosa` ≤ 30, vence el día indicado.
     *
     * @return array{imagenQr: string, idQr: string, fechaVencimiento?: string, bancoDestino?: string, cuentaDestino?: string, idTransaccion?: int}
     */
    public function generarQr(string $alias, string $glosa, float $monto, string $callback, \DateTimeInterface $vence, string $moneda = 'BOB'): array
    {
        return $this->llamar('generaQr', [
            'alias' => $alias, 'callback' => $callback, 'detalleGlosa' => mb_substr($glosa, 0, 30), 'monto' => round($monto, 2),
            'moneda' => $moneda, 'fechaVencimiento' => $vence->format('d/m/Y'), 'tipoSolicitud' => 'API', 'unicoUso' => 'true',
        ]);
    }

    /**
     * 2.4 Estado del QR: `estadoActual` PENDIENTE, PAGADO, INHABILITADO, EXPIRADO o ERROR.
     *
     * @return array{alias: string, estadoActual: string, numeroOrdenOriginante?: string, idQr?: string, monto?: float, nombreCliente?: string, documentoCliente?: string}
     */
    public function estado(string $alias): array
    {
        return $this->llamar('estadoTransaccion', ['alias' => $alias]);
    }

    /** 2.3 Inhabilitar un QR (ya no se puede pagar). */
    public function inhabilitar(string $alias): void
    {
        $this->llamar('inhabilitarPago', ['alias' => $alias]);
    }

    private function llamar(string $metodo, array $datos, bool $reintento = false): array
    {
        $r = $this->http()->withHeaders(['apikeyServicio' => $this->credenciales['apikey_servicio']])
            ->withToken($this->token($reintento))->post($this->url('api_url', $metodo), $datos);
        if ($r->status() === 401 && ! $reintento) {
            return $this->llamar($metodo, $datos, true);
        }

        return $this->objeto($r, $metodo);
    }

    private function objeto(Response $r, string $metodo): array
    {
        $json = $r->json();
        if (! $r->successful() || ! is_array($json) || ($json['codigo'] ?? null) !== '0000') {
            throw new SipError("SIP respondió con error en {$metodo}: ".($json['mensaje'] ?? "HTTP {$r->status()}"), $json['codigo'] ?? null);
        }

        return (array) ($json['objeto'] ?? []);
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout((int) config('services.qr.sip.timeout', 20))
            ->withOptions(['verify' => (bool) config('services.qr.sip.verify_ssl', true)]);
    }

    private function url(string $base, string $metodo): string
    {
        return rtrim((string) config("services.qr.sip.{$base}"), '/').'/'.$metodo;
    }

    /** `exp` del JWT (sin validar la firma: solo para saber hasta cuándo sirve). */
    private static function vencimiento(string $jwt): ?int
    {
        $partes = explode('.', $jwt);
        if (count($partes) !== 3) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr($partes[1], '-_', '+/')), true);

        return isset($payload['exp']) ? (int) $payload['exp'] : null;
    }
}
