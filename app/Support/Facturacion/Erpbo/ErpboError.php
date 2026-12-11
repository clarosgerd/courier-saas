<?php

namespace App\Support\Facturacion\Erpbo;

/** ERPbo respondió, pero con un error que no se arregla reintentando (credenciales, datos). */
class ErpboError extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly ?RespuestaErpbo $respuesta = null)
    {
        parent::__construct($mensaje);
    }
}
