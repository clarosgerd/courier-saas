<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Vuelo;
use App\Support\Air\LlegadasAereas;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageAIR · AIR-07 Llegada (pestaña Llegadas).
 *
 * Vuelos hacia el aeropuerto (en el aire o arribados), "Arribó", recepción por lectura de piezas o
 * de ULD enteros con esperado / leído / faltante, y cierre de la recepción (lo no leído queda como
 * faltante con su excepción). Cuando una AWB queda completa, WhatsApp LLEGADA_AEROPUERTO al
 * consignatario (si la plantilla está aprobada) y empieza a correr el almacenaje.
 */
#[Group('AIR-07 Llegada y entrega en aeropuerto', weight: 7)]
class LlegadaController extends Controller
{
    public function __construct(private LlegadasAereas $llegadas) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'Aeropuerto de destino.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $this->exigirPermisoEnSucursal($request, 'aire.llegadas', (int) $f['sucursal_id']);

        return response()->json(['data' => $this->llegadas->lista((int) $f['sucursal_id'])]);
    }

    /** "Arribó" (por defecto, ahora): las piezas embarcadas pasan a ARR. */
    public function arribo(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.llegadas', $vuelo->destino_id);
        $d = $request->validate(['llegada_real' => ['nullable', 'date']]);

        return response()->json(['data' => $this->llegadas->arribo($vuelo, $d['llegada_real'] ?? null, $request->user())]);
    }

    /** Esperado, leído y faltante por AWB. */
    public function recepcion(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.llegadas', $vuelo->destino_id);

        return response()->json(['data' => $this->llegadas->recepcion($vuelo)]);
    }

    /** Leer el código de una pieza o de un ULD del vuelo: `resultado` OK o DUPLICADA. */
    public function leer(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.llegadas', $vuelo->destino_id);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->llegadas->leer($vuelo, $d['codigo'], $request->user())]);
    }

    /** Cerrar la recepción: lo no leído queda faltante. */
    public function cerrar(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.llegadas', $vuelo->destino_id);

        return response()->json(['data' => $this->llegadas->cerrar($vuelo, $request->user())]);
    }
}
