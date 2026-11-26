<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use Illuminate\Validation\ValidationException;

/** Crédito de un cliente (cuenta corriente): lo que puede enviar a crédito. Mostrador y StageCLI. */
class CreditoCliente
{
    public static function saldo(Cliente $cliente): float
    {
        return (float) CuentaCorrienteMov::where('cliente_id', $cliente->id)->sum('importe');
    }

    /** Línea menos saldo (null = el cliente no tiene crédito). */
    public static function disponible(Cliente $cliente): ?float
    {
        return $cliente->modalidad_pago === 'CREDITO' ? round((float) $cliente->limite_credito - self::saldo($cliente), 2) : null;
    }

    /** Que el envío entre en su crédito, o 422 en `$campo`. */
    public static function exigir(Cliente $cliente, float $total, string $campo = 'modalidad_pago'): void
    {
        $disponible = self::disponible($cliente);
        if ($disponible === null) {
            throw ValidationException::withMessages([$campo => "{$cliente->nombre} no tiene crédito habilitado."]);
        }
        if ($total > $disponible) {
            throw ValidationException::withMessages([$campo => 'El envío (Bs '.number_format($total, 2, ',', '.').') supera el crédito disponible (Bs '.number_format(max(0, $disponible), 2, ',', '.').').']);
        }
    }
}
