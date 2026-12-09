<?php

namespace App\Support\Pagos;

use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Datos de la pasarela QR de una empresa (`tenants.qr_gateway_config`, encriptado): cada courier
 * cobra en su propia cuenta, así que las credenciales son de la empresa, no de la plataforma.
 *
 * Proveedor SIP (MC4): `username`, `password`, `apikey` (para el token), `apikey_servicio` (para el
 * resto) y, opcional, `callback_usuario`/`callback_password` (el Basic Auth que SIP manda al avisar
 * un pago). `callback_token` lo genera la plataforma: va en la URL del aviso y es lo que lo valida.
 */
class ConfigPasarelaQr
{
    public const PROVEEDORES = ['SIP' => 'SIP (MC4)'];

    public const SECRETOS = ['password', 'apikey', 'apikey_servicio', 'callback_password'];

    /** @return array<string, mixed>|null */
    public static function de(?Tenant $tenant): ?array
    {
        $raw = $tenant?->qr_gateway_config;
        $datos = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($datos) && ! empty($datos['proveedor']) ? $datos : null;
    }

    /** Guarda los datos; los secretos que no vienen se conservan, y el token del aviso se genera una vez. */
    public static function guardar(Tenant $tenant, array $nuevos): array
    {
        $actual = self::de($tenant) ?? [];
        $datos = [...$actual, ...array_filter($nuevos, fn ($v) => $v !== null && $v !== '')];
        $datos['callback_token'] ??= Str::random(40);
        $tenant->qr_gateway_config = json_encode($datos);
        $tenant->save();

        return $datos;
    }

    public static function quitar(Tenant $tenant): void
    {
        $tenant->qr_gateway_config = null;
        $tenant->save();
    }

    /** Lo que se puede mostrar: sin secretos (solo si están cargados). */
    public static function publico(?array $datos): array
    {
        if (! $datos) {
            return ['configurada' => false, 'proveedor' => null];
        }

        return [
            'configurada' => true,
            'proveedor' => $datos['proveedor'],
            'proveedor_nombre' => self::PROVEEDORES[$datos['proveedor']] ?? $datos['proveedor'],
            'username' => $datos['username'] ?? null,
            'callback_usuario' => $datos['callback_usuario'] ?? null,
            /** Qué secretos están cargados (nunca su valor). */
            'secretos' => collect(self::SECRETOS)->mapWithKeys(fn ($s) => [$s => filled($datos[$s] ?? null)])->all(),
        ];
    }
}
