<?php

namespace App\Support\Facturacion;

/** Lo que respondió el facturador: aceptada (con número/CUF/PDF) o rechazada (con el motivo). */
final class ResultadoFacturacion
{
    private function __construct(
        public readonly bool $aceptada,
        public readonly array $respuesta,
        public readonly ?string $numero = null,
        public readonly ?string $cuf = null,
        public readonly ?string $urlPdf = null,
        public readonly ?string $motivoRechazo = null,
    ) {}

    public static function aceptada(array $respuesta, ?string $numero = null, ?string $cuf = null, ?string $urlPdf = null): self
    {
        return new self(true, $respuesta, $numero, $cuf, $urlPdf);
    }

    public static function rechazada(string $motivo, array $respuesta): self
    {
        return new self(false, $respuesta, motivoRechazo: $motivo);
    }
}
