<?php

namespace App\Support\Facturacion;

use Carbon\CarbonImmutable;

/**
 * Lo que respondió el facturador: aceptada (con número, CUF y, con ERPbo, el XML firmado y la fecha
 * de emisión) o rechazada (con el motivo y el código de ERPbo, si vino).
 */
final class ResultadoFacturacion
{
    private function __construct(
        public readonly bool $aceptada,
        public readonly array $respuesta,
        public readonly ?string $numero = null,
        public readonly ?string $cuf = null,
        public readonly ?string $urlPdf = null,
        public readonly ?string $motivoRechazo = null,
        public readonly ?string $xml = null,
        public readonly ?CarbonImmutable $emitidaEn = null,
        public readonly ?int $codigo = null,
    ) {}

    public static function aceptada(array $respuesta, ?string $numero = null, ?string $cuf = null, ?string $urlPdf = null, ?string $xml = null, ?CarbonImmutable $emitidaEn = null): self
    {
        return new self(true, $respuesta, $numero, $cuf, $urlPdf, xml: $xml, emitidaEn: $emitidaEn);
    }

    public static function rechazada(string $motivo, array $respuesta, ?int $codigo = null): self
    {
        return new self(false, $respuesta, motivoRechazo: $motivo, codigo: $codigo);
    }
}
