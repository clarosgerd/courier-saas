<?php

namespace App\Http\Controllers\Mensajero;

use App\Http\Controllers\Controller;
use App\Models\Tarea;
use App\Support\Mensajero\BolsaRecojos;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageMESSENGER · MSG-04 Bolsa de recojos.
 *
 * `GET /mensajero/bolsa`: su posición (para el mapa), los recojos publicados de sus sucursales dentro
 * del radio (cliente, distancia, franja, bultos aproximados, "hace N min") y el contador "Tienes 3 de 5
 * recojos simultáneos". `POST /mensajero/bolsa/{recojo}/aceptar`: lo suma a sus Recojos; si otro lo
 * tomó antes, 409 `YA_TOMADO` ("Otro mensajero ya aceptó este recojo"); al tope, 422.
 */
#[Group('MSG-04 Bolsa de recojos', weight: 4)]
class BolsaController extends Controller
{
    public function __construct(private BolsaRecojos $bolsa) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->bolsa->listar($request->user())]);
    }

    public function aceptar(Request $request, int $recojo): JsonResponse
    {
        $r = $this->bolsa->aceptar($recojo, $request->user());

        return response()->json(['data' => [
            'recojo_id' => $r->id, 'estado' => $r->estado,
            'tarea_id' => Tarea::where('solicitud_id', $r->id)->where('user_id', $request->user()->id)->whereIn('estado', ['ASIGNADA', 'EN_CAMINO'])->latest('id')->value('id'),
            'contador' => $this->bolsa->contador($request->user()),
        ]]);
    }
}
