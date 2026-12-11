<?php

namespace App\Support\Facturacion;

use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\Erpbo\RespuestaErpbo;
use Illuminate\Support\Facades\Cache;

/**
 * Verifica un NIT en el padrón del SIN (`api_consultar_nit` de ERPbo): VALIDO (986), INVALIDO (994)
 * o NO_DISPONIBLE (sin ERPbo configurado, ERPbo caído u otra respuesta). Si es inválido y el
 * comprador lo confirma, la factura sale con código de excepción 1 (el SIN la acepta igual).
 *
 * Las respuestas válidas/inválidas quedan en caché un día por empresa.
 */
class VerificadorNit
{
    public const VALIDO = 'VALIDO';

    public const INVALIDO = 'INVALIDO';

    public const NO_DISPONIBLE = 'NO_DISPONIBLE';

    /** @return array{estado: string, mensaje: string} */
    public function verificar(string $nit): array
    {
        $nit = trim($nit);
        if (! preg_match('/^\d{5,20}$/', $nit)) {
            return ['estado' => self::INVALIDO, 'mensaje' => 'El NIT son solo números (5 a 20 dígitos).'];
        }
        $cliente = config('services.facturacion.driver') === 'erpbo' ? ErpboCliente::deEmpresa() : null;
        if (! $cliente) {
            return ['estado' => self::NO_DISPONIBLE, 'mensaje' => 'La verificación de NIT funciona con la facturación de ERPbo activa.'];
        }

        $clave = 'erpbo-nit:'.tenant()?->getTenantKey().':'.$nit;
        if ($guardado = Cache::get($clave)) {
            return $guardado;
        }
        try {
            $r = $cliente->consultarNit($nit);
        } catch (FacturadorNoDisponible|ErpboError $e) {
            return ['estado' => self::NO_DISPONIBLE, 'mensaje' => 'No se pudo verificar ahora: '.$e->getMessage()];
        }
        $resultado = match ($r->codigo) {
            RespuestaErpbo::NIT_ACTIVO => ['estado' => self::VALIDO, 'mensaje' => 'NIT activo en el padrón del SIN.'],
            RespuestaErpbo::NIT_INVALIDO => ['estado' => self::INVALIDO, 'mensaje' => 'El NIT no es válido o no existe en el padrón del SIN. Si el comprador lo confirma, la factura puede salir igual (con excepción).'],
            default => null,
        };
        if (! $resultado) {
            return ['estado' => self::NO_DISPONIBLE, 'mensaje' => 'ERPbo no pudo verificar el NIT: '.$r->mensaje()];
        }
        Cache::put($clave, $resultado, now()->addDay());

        return $resultado;
    }
}
