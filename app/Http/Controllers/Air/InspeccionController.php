<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Guia;
use App\Support\Air\AceptacionAerea;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageAIR · AIR-02 Inspección de seguridad.
 *
 * Cola: las AWB del aeropuerto todavía sin inspección aprobada (los expedidores conocidos vigentes no
 * la necesitan). Registrar: método (rayos X, manual, trazas, canino), resultado (aprobada, rechazada,
 * requiere apertura), fotos y observaciones; el inspector es quien la registra. Una AWB sin inspección
 * aprobada no se puede confirmar en un vuelo (candado en AIR-04).
 */
#[Group('AIR-02 Inspección de seguridad', weight: 2)]
class InspeccionController extends Controller
{
    #[QueryParameter('sucursal_id', type: 'int', required: true, description: 'Aeropuerto de origen.')]
    public function cola(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $guias = Guia::with('cliente:id,nombre,expedidor_conocido,expedidor_conocido_vence')->where('tipo', 'AWB')->where('sucursal_origen_id', $f['sucursal_id'])
            ->whereNotIn('estado', ['ANU', 'ENT'])->orderBy('created_at')->limit(200)->get()
            ->reject(fn (Guia $g) => AceptacionAerea::habilitada($g));

        return response()->json(['data' => $guias->map(fn (Guia $g) => [
            'id' => $g->id, 'awb' => AceptacionAerea::awb($g), 'expedidor' => $g->cliente?->nombre, 'tipo_carga' => $g->tipo_carga, 'naturaleza' => $g->descripcion,
            'piezas' => (int) $g->total_piezas, 'peso_kg' => (float) $g->peso_real_kg,
            'restringida' => (bool) DB::table('tipo_carga')->where('codigo', $g->tipo_carga)->value('restringida'),
            'ultima' => DB::table('inspeccion_seguridad')->where('guia_id', $g->id)->latest('inspeccionada_en')->first(['resultado', 'metodo', 'observaciones']),
        ])->values()]);
    }

    /** Registrar la inspección (multipart si van fotos). */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'guia_id' => ['required', 'uuid'],
            'metodo' => ['required', Rule::in(['RAYOS_X', 'MANUAL', 'TRAZAS', 'CANINO'])],
            'resultado' => ['required', Rule::in(['APROBADA', 'RECHAZADA', 'REQUIERE_APERTURA'])],
            'observaciones' => ['required_unless:resultado,APROBADA', 'nullable', 'string', 'max:1000'],
            'fotos' => ['nullable', 'array', 'max:6'], 'fotos.*' => ['image', 'max:6144'],
        ]);
        $g = Guia::where('tipo', 'AWB')->findOrFail($d['guia_id']);
        $this->exigirPermisoEnSucursal($request, 'aire.inspeccionar', $g->sucursal_origen_id);
        $fotos = array_map(fn ($f) => $f->store("inspecciones/{$g->id}", 'local'), $request->file('fotos', []));
        $id = DB::table('inspeccion_seguridad')->insertGetId(['guia_id' => $g->id, 'metodo' => $d['metodo'], 'resultado' => $d['resultado'],
            'inspector_id' => $request->user()->id, 'observaciones' => $d['observaciones'] ?? null, 'fotos' => $fotos ? json_encode($fotos) : null,
            'inspeccionada_en' => now()->format('Y-m-d H:i:s')]);

        return response()->json(['data' => ['id' => $id, 'awb' => AceptacionAerea::awb($g), 'resultado' => $d['resultado'], 'fotos' => count($fotos),
            'habilitada_para_vuelo' => AceptacionAerea::habilitada($g)]], 201);
    }
}
