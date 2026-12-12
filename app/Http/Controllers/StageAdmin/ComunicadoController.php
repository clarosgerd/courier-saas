<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Calendario\Calendario;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageADMIN · comunicados a los mensajeros (MSG-17 Avisos): de toda la empresa o de una sucursal,
 * importantes arriba, con vigencia; cuántos mensajeros lo leyeron.
 */
#[Group('ADM-05 Personal y flota', weight: 5)]
class ComunicadoController extends Controller
{
    public function index(): JsonResponse
    {
        $lista = DB::table('comunicado')->leftJoin('branches', 'branches.id', '=', 'comunicado.sucursal_id')->orderByDesc('comunicado.publicado_en')->orderByDesc('comunicado.id')->limit(200)
            ->get(['comunicado.*', 'branches.abreviatura as sucursal']);
        $leidos = DB::table('comunicado_lectura')->whereIn('comunicado_id', $lista->pluck('id'))->groupBy('comunicado_id')->selectRaw('comunicado_id, count(*) as n')->pluck('n', 'comunicado_id');

        return response()->json(['data' => $lista->map(fn ($c) => $this->json($c, (int) ($leidos[$c->id] ?? 0)))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'titulo' => ['required', 'string', 'max:150'], 'cuerpo' => ['required', 'string', 'max:5000'],
            /** Sin sucursal: para toda la empresa. */
            'sucursal_id' => ['nullable', 'integer', 'exists:branches,id'],
            'importante' => ['sometimes', 'boolean'], 'vigente_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);
        $this->exigirPermisoSobreRegistro($request, 'comunicado.gestionar', $d['sucursal_id'] ?? null);
        $id = DB::table('comunicado')->insertGetId([
            'titulo' => $d['titulo'], 'cuerpo' => $d['cuerpo'], 'sucursal_id' => $d['sucursal_id'] ?? null, 'importante' => $request->boolean('importante'),
            'vigente_hasta' => $d['vigente_hasta'] ?? null, 'publicado_en' => now()->format('Y-m-d H:i:s'), 'created_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $c = DB::table('comunicado')->leftJoin('branches', 'branches.id', '=', 'comunicado.sucursal_id')->where('comunicado.id', $id)->first(['comunicado.*', 'branches.abreviatura as sucursal']);

        return response()->json(['data' => $this->json($c, 0)], 201);
    }

    public function destroy(Request $request, int $comunicado): JsonResponse
    {
        $c = DB::table('comunicado')->where('id', $comunicado)->first();
        abort_if(! $c, 404);
        $this->exigirPermisoSobreRegistro($request, 'comunicado.gestionar', $c->sucursal_id);
        DB::table('comunicado')->where('id', $comunicado)->delete();

        return response()->json(null, 204);
    }

    private function json(object $c, int $leidos): array
    {
        return [
            'id' => $c->id, 'titulo' => $c->titulo, 'cuerpo' => $c->cuerpo, 'sucursal' => $c->sucursal, 'sucursal_id' => $c->sucursal_id,
            'importante' => (bool) $c->importante, 'publicado_en' => Calendario::local($c->publicado_en), 'vigente_hasta' => $c->vigente_hasta,
            /** Mensajeros que lo marcaron como leído. */
            'leidos' => $leidos,
        ];
    }
}
