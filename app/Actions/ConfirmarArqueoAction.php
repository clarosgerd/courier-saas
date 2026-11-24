<?php

namespace App\Actions;

use App\Models\Arqueo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Confirma un arqueo DECLARADO -- separado de `DeclararArqueoAction` a
 * propósito (quien declara es el mensajero, quien confirma es un
 * cajero/admin de la sucursal que recibe la plata físicamente): misma
 * separación de funciones ya aplicada en `ApproveSettlementAction` (T22),
 * "prevención de fraude interno".
 */
class ConfirmarArqueoAction
{
    public function handle(Arqueo $arqueo): Arqueo
    {
        if ($arqueo->estado !== 'DECLARADO') {
            throw ValidationException::withMessages([
                'arqueo' => ['Este arqueo ya fue confirmado.'],
            ]);
        }

        $arqueo->update([
            'estado' => (float) $arqueo->diferencia === 0.0 ? 'CONFIRMADO' : 'CON_DIFERENCIA',
            'confirmado_por' => Auth::id(),
            'confirmado_en' => now(),
        ]);

        // Un cierre de caja del mostrador (ADM-20) no tiene jornada de mensajero.
        if ($arqueo->estado === 'CONFIRMADO') {
            $arqueo->jornada?->update(['estado' => 'CUADRADA']);
        }

        return $arqueo;
    }
}
