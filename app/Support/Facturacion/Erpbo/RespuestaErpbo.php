<?php

namespace App\Support\Facturacion\Erpbo;

/**
 * Respuesta de ERPbo. Todas tienen la misma forma: `{"TRANSACCION": bool, "DESCRIPCION": "...",
 * "CODIGO": n, ...datos}` (ver `tests/Fixtures/erpbo`). `ok` es `TRANSACCION`; un rechazo de
 * negocio llega con HTTP 403 y `TRANSACCION: false`, un error de validación del body con 400.
 *
 * Códigos vistos: 908 factura VALIDADA, 905 anulación confirmada, 907 reversión confirmada,
 * 690 VALIDA / 691 ANULADA (verificación), 721 ya anulada, 725 factura no encontrada, 986 NIT
 * activo, 994 NIT inválido (se reenvía con `codigoExcepcion` 1), 700 token inexistente,
 * 730 servicios del SIN en línea.
 */
final class RespuestaErpbo
{
    public const FACTURA_VALIDADA = 908;

    public const ANULACION_CONFIRMADA = 905;

    public const REVERSION_CONFIRMADA = 907;

    public const VERIFICADA_VALIDA = 690;

    public const VERIFICADA_ANULADA = 691;

    public const YA_ANULADA = 721;

    public const NO_ENCONTRADA = 725;

    public const NIT_ACTIVO = 986;

    public const NIT_INVALIDO = 994;

    public const TOKEN_INVALIDO = 700;

    public const SERVICIOS_EN_LINEA = 730;

    /** @param  array<string, mixed>|list<mixed>  $datos */
    public function __construct(
        public readonly int $http,
        public readonly bool $ok,
        public readonly ?int $codigo,
        public readonly ?string $descripcion,
        public readonly array $datos,
    ) {}

    public static function de(int $http, mixed $json): self
    {
        $datos = is_array($json) ? $json : [];
        $esLista = array_is_list($datos) && $datos !== [];

        return new self(
            http: $http,
            ok: $esLista ? $http < 300 : (bool) ($datos['TRANSACCION'] ?? false),
            codigo: isset($datos['CODIGO']) && is_numeric($datos['CODIGO']) ? (int) $datos['CODIGO'] : null,
            descripcion: isset($datos['DESCRIPCION']) ? trim((string) $datos['DESCRIPCION']) : null,
            datos: $datos,
        );
    }

    /** Mensaje para mostrar: la descripción de ERPbo, o el HTTP si no vino. */
    public function mensaje(): string
    {
        return $this->descripcion ?: "ERPbo respondió HTTP {$this->http}";
    }
}
