<?php

namespace App\Support\Facturacion;

use Illuminate\Validation\Rule;

/**
 * Datos de factura que se piden al cobrar (todos opcionales: sin ellos, los del pagador). Además de
 * NIT/CI y razón social, el SIN usa el tipo de documento (CI, NIT, PAS, CEX, OD), el complemento
 * del CI y el correo al que ERPbo manda la factura.
 */
class DatosFactura
{
    /** @return array<string, array<int, mixed>> */
    public static function reglas(string $prefijo = 'factura.'): array
    {
        return [
            "{$prefijo}nit_ci" => ['nullable', 'string', 'max:20'],
            "{$prefijo}razon_social" => ['nullable', 'string', 'max:200'],
            "{$prefijo}tipo_documento" => ['nullable', Rule::exists('tipo_documento', 'codigo')],
            "{$prefijo}complemento" => ['nullable', 'string', 'max:5'],
            "{$prefijo}correo" => ['nullable', 'email', 'max:150'],
        ];
    }
}
