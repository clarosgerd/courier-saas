<?php

namespace App\Support\Pagos;

use Illuminate\Http\JsonResponse;

/**
 * No se pudo emitir el QR: la empresa no configuró su pasarela (422 `QR_NO_CONFIGURADO`) o el
 * proveedor no respondió (503 `QR_NO_DISPONIBLE`). Donde el QR acompaña a algo que ya se creó
 * (la guía), se atrapa y se responde sin QR: se pide otro con el endpoint del QR.
 */
class QrNoDisponible extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly string $codigo, public readonly int $status)
    {
        parent::__construct($mensaje);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'codigo' => $this->codigo], $this->status);
    }
}
