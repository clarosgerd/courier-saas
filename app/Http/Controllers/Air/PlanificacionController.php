<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Vuelo;
use App\Support\Air\PlanificacionVuelo;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageAIR · AIR-04 Planificación de carga del vuelo.
 *
 * Cabecera: el vuelo con cuenta regresiva al cierre de carga y barras de capacidad (kg y m³) con lo
 * reservado y lo confirmado, más alertas (roja si se supera la capacidad). Izquierda: AWB aceptadas
 * de la ruta sin vuelo, con prioridad, peso, antigüedad y candado si no tienen inspección. Derecha:
 * las asignadas. Arrastrar = asignar; "Desembarcar" = sacarla con motivo (y pasarla a otro vuelo).
 * Una AWB con candado se puede reservar, pero no confirmar. Las sacas de courrier interlínea vienen
 * en una versión posterior.
 */
#[Group('AIR-04 Planificación de carga', weight: 4)]
class PlanificacionController extends Controller
{
    public function __construct(private PlanificacionVuelo $planificacion) {}

    public function show(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.planificar', $vuelo->origen_id);

        return response()->json(['data' => $this->planificacion->tablero($vuelo)]);
    }

    /** Asignar (arrastrar) AWB al vuelo; con `confirmar`, quedan confirmadas (exige inspección). */
    public function asignar(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.planificar', $vuelo->origen_id);
        $d = $request->validate(['guia_ids' => ['required', 'array', 'min:1', 'max:100'], 'guia_ids.*' => ['uuid'], 'confirmar' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->planificacion->asignar($vuelo, $d['guia_ids'], (bool) ($d['confirmar'] ?? false), $request->user())]);
    }

    /** Confirmar reservas del vuelo (candado: inspección aprobada o expedidor conocido). */
    public function confirmar(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.planificar', $vuelo->origen_id);
        $d = $request->validate(['guia_ids' => ['required', 'array', 'min:1', 'max:100'], 'guia_ids.*' => ['uuid']]);

        return response()->json(['data' => $this->planificacion->confirmar($vuelo, $d['guia_ids'])]);
    }

    /** "Desembarcar": sacar la AWB con motivo; con `vuelo_destino_id`, pasarla a otro vuelo de la ruta. */
    public function desembarcar(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.planificar', $vuelo->origen_id);
        $d = $request->validate(['guia_id' => ['required', 'uuid'], 'motivo' => ['required', 'string', 'max:500'],
            'vuelo_destino_id' => ['nullable', 'integer', 'exists:vuelo,id']]);

        return response()->json(['data' => $this->planificacion->desembarcar($vuelo, $d['guia_id'], $d['motivo'], $d['vuelo_destino_id'] ?? null, $request->user())]);
    }
}
