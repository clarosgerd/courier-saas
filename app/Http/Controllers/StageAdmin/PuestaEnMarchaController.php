<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Empresa\PuestaEnMarcha;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · Puesta en marcha (permiso empresa.configurar): la lista de lo que hay que configurar para que la
 * empresa opere, con el estado de cada cosa (OK / FALTA / PENDIENTE), el detalle y el endpoint donde
 * se configura. `puede_operar` es true cuando no falta nada necesario. Las reglas de excepción y las
 * tarifas de seguro tienen valores por defecto que se aplican con `POST .../aplicar`.
 */
#[Group('ADM-01 Empresa', weight: 1)]
class PuestaEnMarchaController extends Controller
{
    public function __construct(private PuestaEnMarcha $pem) {}

    public function show(): JsonResponse
    {
        $items = $this->pem->items();

        return response()->json(['data' => ['resumen' => $this->pem->resumen($items), 'items' => $items]]);
    }

    /** Aplica los valores por defecto (sin pisar lo que ya está): `items` = reglas_excepcion y/o seguro; sin `items`, los dos. */
    public function aplicar(Request $request): JsonResponse
    {
        $d = $request->validate(['items' => ['sometimes', 'array'], 'items.*' => [Rule::in(PuestaEnMarcha::APLICABLES)]]);
        $creados = $this->pem->aplicar($d['items'] ?? PuestaEnMarcha::APLICABLES);
        $items = $this->pem->items();

        return response()->json(['data' => ['creados' => $creados, 'resumen' => $this->pem->resumen($items), 'items' => $items]]);
    }
}
