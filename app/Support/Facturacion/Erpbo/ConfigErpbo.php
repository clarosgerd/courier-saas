<?php

namespace App\Support\Facturacion\Erpbo;

use App\Models\Tenant;

/**
 * Credenciales de ERPbo de una empresa (`tenants.sin_credentials`, encriptado): cada courier factura
 * con su propio NIT, así que son de la empresa, no de la plataforma. La URL de ERPbo es común
 * (`services.erpbo.url`).
 *
 * - `nit`, `usuario` y `password`: los de la cuenta de la empresa en ERPbo (usuario SIAT).
 * - `imeimac`: identificador del equipo que factura, registrado en ERPbo (la plataforma es un solo
 *   "equipo" para ERPbo: se usa el mismo en todas las sucursales).
 * - `usuario_factura`: nombre que va en el campo `usuario` de cada factura (por defecto, el usuario).
 */
class ConfigErpbo
{
    public const SECRETOS = ['password'];

    /** @return array{nit: string, usuario: string, password: string, imeimac: string, usuario_factura?: ?string}|null */
    public static function de(?Tenant $tenant): ?array
    {
        $raw = $tenant?->sin_credentials;
        $datos = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        return is_array($datos) && filled($datos['nit'] ?? null) && filled($datos['password'] ?? null) ? $datos : null;
    }

    /** Guarda los datos; la contraseña que no viene se conserva. */
    public static function guardar(Tenant $tenant, array $nuevos): array
    {
        $actual = self::de($tenant) ?? [];
        $datos = [...$actual, ...array_filter($nuevos, fn ($v) => $v !== null && $v !== '')];
        if (array_key_exists('usuario_factura', $nuevos) && blank($nuevos['usuario_factura'])) {
            unset($datos['usuario_factura']);
        }
        $tenant->sin_credentials = json_encode($datos);
        $tenant->save();

        return $datos;
    }

    public static function quitar(Tenant $tenant): void
    {
        $tenant->sin_credentials = null;
        $tenant->save();
    }

    /** Lo que se puede mostrar: sin la contraseña (solo si está cargada). */
    public static function publico(?array $datos): array
    {
        if (! $datos) {
            return ['configurada' => false, 'nit' => null, 'usuario' => null, 'imeimac' => null, 'usuario_factura' => null, 'password_cargada' => false];
        }

        return [
            'configurada' => true,
            'nit' => (string) $datos['nit'],
            'usuario' => $datos['usuario'] ?? null,
            'imeimac' => $datos['imeimac'] ?? null,
            'usuario_factura' => $datos['usuario_factura'] ?? null,
            'password_cargada' => filled($datos['password'] ?? null),
        ];
    }
}
