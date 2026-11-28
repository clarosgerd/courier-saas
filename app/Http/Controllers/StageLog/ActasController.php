<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-06 actas de carga y descarga de los vehículos de los mensajeros (MSG-05 y MSG-16):
 * el operador ve el mismo progreso que el mensajero y confirma el acta en la web.
 */
#[Group('LOG-06/08 Almacén y consolidación', weight: 6)]
class ActasController extends Controller
{
    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('tipo', type: "'CARGA'|'DESCARGA'")]
    #[QueryParameter('fecha', type: 'string', description: 'Y-m-d (La Paz). Default hoy.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'tipo' => ['sometimes', Rule::in(['CARGA', 'DESCARGA'])], 'fecha' => ['sometimes', 'date_format:Y-m-d']]);
        $fecha = $f['fecha'] ?? now()->setTimezone('America/La_Paz')->toDateString();
        $actas = DB::table('acta_vehiculo as a')->join('jornada as j', 'j.id', '=', 'a.jornada_id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('users as o', 'o.id', '=', 'a.operador_id')
            ->where('j.sucursal_id', $f['sucursal_id'])->whereDate('j.fecha', $fecha)->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('a.tipo', $t))
            ->orderByDesc('a.id')->get(['a.*', 'u.name as mensajero', 'o.name as operador']);

        return response()->json(['data' => $actas->map(fn ($a) => $this->json($a))->values()]);
    }

    /** El operador confirma el acta (recibió o entregó las piezas que dice el mensajero). */
    public function confirmar(Request $request, int $acta): JsonResponse
    {
        $a = DB::table('acta_vehiculo as a')->join('jornada as j', 'j.id', '=', 'a.jornada_id')->where('a.id', $acta)->first(['a.*', 'j.sucursal_id']);
        abort_if(! $a, 404);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', $a->sucursal_id);
        if (! $a->confirmado_mensajero_en) {
            throw ValidationException::withMessages(['acta' => 'El mensajero todavía no terminó de leer las piezas.']);
        }
        if ($a->confirmado_operador_en) {
            throw ValidationException::withMessages(['acta' => 'El acta ya está confirmada.']);
        }
        DB::table('acta_vehiculo')->where('id', $acta)->update(['operador_id' => $request->user()->id, 'confirmado_operador_en' => now()->format('Y-m-d H:i:s')]);
        $a = DB::table('acta_vehiculo as a')->join('users as u', 'u.id', '=', 'a.user_id')->leftJoin('users as o', 'o.id', '=', 'a.operador_id')
            ->where('a.id', $acta)->first(['a.*', 'u.name as mensajero', 'o.name as operador']);

        return response()->json(['data' => $this->json($a)]);
    }

    private function json(object $a): array
    {
        return [
            'id' => $a->id, 'tipo' => $a->tipo, 'estado' => $a->estado, 'mensajero' => $a->mensajero, 'ruta_id' => $a->ruta_id,
            'esperadas' => (int) $a->piezas_esperadas, 'leidas' => (int) $a->piezas_leidas,
            'texto' => "{$a->piezas_leidas} de {$a->piezas_esperadas}",
            'faltantes' => json_decode($a->faltantes ?? '[]', true),
            'confirmado_mensajero_en' => $a->confirmado_mensajero_en ? substr((string) $a->confirmado_mensajero_en, 0, 16) : null,
            'confirmado_operador_en' => $a->confirmado_operador_en ? substr((string) $a->confirmado_operador_en, 0, 16) : null,
            'operador' => $a->operador,
        ];
    }
}
