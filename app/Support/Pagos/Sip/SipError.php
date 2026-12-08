<?php

namespace App\Support\Pagos\Sip;

/** Respuesta de error (o inesperada) del servicio SIP de MC4. `codigoSip`: el `codigo` que devolvió, si hubo. */
class SipError extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly ?string $codigoSip = null)
    {
        parent::__construct($mensaje);
    }
}
