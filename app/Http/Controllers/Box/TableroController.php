<?php

namespace App\Http\Controllers\Box;

use App\Http\Controllers\Controller;
use App\Support\Box\TableroBox;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageBOX · Tablero: los indicadores del encabezado (en Miami, en tránsito, por cobrar en USD y Bs,
 * sin identificar y urgentes, prealertas pendientes, tipo de cambio del día cargado o no).
 */
#[Group('BOX-00 Tablero', weight: 0)]
class TableroController extends Controller
{
    #[QueryParameter('sucursal_id', type: 'int', description: 'Un warehouse o sucursal (sin esto, toda la empresa).')]
    public function __invoke(Request $request, TableroBox $tablero): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['nullable', 'integer']]);
        $s = $this->sucursalParaVista($request, 'box.tablero', $f['sucursal_id'] ?? null);

        return response()->json(['data' => $tablero->indicadores($s)]);
    }
}
