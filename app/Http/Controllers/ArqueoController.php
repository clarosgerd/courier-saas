<?php

namespace App\Http\Controllers;

use App\Actions\ConfirmarArqueoAction;
use App\Actions\DeclararArqueoAction;
use App\Models\Arqueo;
use App\Models\Jornada;
use App\Support\Jornadas\ResuelveJornadaDelDia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * "Cierre de mensajero" sobre `pago`+`jornada` -- diseño nuevo de esta
 * sesión (ver `DeclararArqueoAction`). `Settlement`/`SettlementController`
 * (T22) sigue activo en paralelo, sin tocarse.
 */
class ArqueoController extends Controller
{
    /** El mensajero declara el cierre de SU propia jornada de hoy -- nunca la de otro. */
    public function declarar(Request $request, DeclararArqueoAction $action): JsonResponse
    {
        $jornada = ResuelveJornadaDelDia::actual(Auth::id());
        if (! $jornada) {
            throw ValidationException::withMessages([
                'jornada' => ['No tenés ninguna jornada abierta hoy.'],
            ]);
        }

        $data = $request->validate([
            'importe_entregado' => ['required', 'numeric', 'min:0'],
            'denominaciones' => ['nullable', 'array'],
            'observaciones' => ['nullable', 'string'],
        ]);

        return response()->json(['data' => $action->handle($jornada, $data)], 201);
    }

    public function confirmar(Request $request, Arqueo $arqueo, ConfirmarArqueoAction $action): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'caja.gestionar', $arqueo->sucursal_id);

        return response()->json(['data' => $action->handle($arqueo)]);
    }
}
