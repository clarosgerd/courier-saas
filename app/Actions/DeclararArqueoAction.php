<?php

namespace App\Actions;

use App\Models\Arqueo;
use App\Models\Jornada;
use App\Models\Pago;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * "Cierre de mensajero" sobre `pago`+`jornada` -- diseño nuevo de esta
 * sesión, no una función de Postgres que ya existiera (a diferencia del
 * resto de los wirings). Reemplaza en concepto a `CreateSettlementAction`
 * (T22), sin tocar `Settlement` (decisión previa del usuario: sigue activo
 * en paralelo).
 *
 * `importe_esperado` es la suma real de lo que el mensajero cobró en
 * efectivo por COD en su jornada (`pago.concepto='COD'`,
 * `pago.medio='EFECTIVO'`, ya `CONFIRMADO` -- se crean uno por uno al
 * entregar, ver `RecordGuiaEventoAction`), no un número que mande el
 * cliente. `importe_entregado` es lo que el mensajero declara que está
 * entregando físicamente -- puede no coincidir (`arqueo.diferencia`,
 * columna generada por Postgres).
 */
class DeclararArqueoAction
{
    /** @param  array{importe_entregado: float, denominaciones?: ?array, observaciones?: ?string}  $data */
    public function handle(Jornada $jornada, array $data): Arqueo
    {
        if ($jornada->estado !== 'ABIERTA') {
            throw ValidationException::withMessages([
                'jornada' => ['Esta jornada ya fue cerrada.'],
            ]);
        }

        $importeEsperado = Pago::where('jornada_id', $jornada->id)
            // El efectivo que tiene encima: contra entrega (COD) y envíos cobrados (FLETE: por cobrar o al contado en el recojo).
            ->whereIn('concepto', ['COD', 'FLETE'])->where('medio', 'EFECTIVO')->where('estado', 'CONFIRMADO')
            ->sum('importe');

        $arqueo = Arqueo::create([
            'sucursal_id' => $jornada->sucursal_id,
            'jornada_id' => $jornada->id,
            'responsable_id' => $jornada->user_id,
            'importe_esperado' => $importeEsperado,
            'importe_entregado' => $data['importe_entregado'],
            'denominaciones' => $data['denominaciones'] ?? null,
            'observaciones' => $data['observaciones'] ?? null,
            'declarado_en' => now(),
            'realizado_por' => Auth::id(),
        ]);

        $jornada->update(['estado' => 'CERRADA', 'fin' => now()]);

        // `diferencia` es GENERATED ALWAYS AS ... STORED en Postgres --
        // Eloquent::create() no la trae de vuelta sola (mismo motivo de
        // refresh() ya documentado para columnas/triggers que escribe la BD).
        return $arqueo->refresh();
    }
}
