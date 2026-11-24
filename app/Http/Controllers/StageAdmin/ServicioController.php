<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TipoCarga;
use App\Models\TipoCliente;
use App\Support\Tarifas\ServicioReglas;
use App\Support\Tarifas\TarifarioReglas;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * StageADMIN · ADM-07 Servicios (solo admin). Mismas reglas que el panel web (`ServicioReglas`).
 * Sin borrar: un servicio puede estar en guías (`guia.servicio_id`), se desactiva con `activo: false`.
 */
#[Group('ADM-07 Servicios', weight: 7)]
class ServicioController extends Controller
{
    /** Catálogos que necesitan los formularios de servicios y tarifarios. */
    public function catalogos(): JsonResponse
    {
        return response()->json(['data' => [
            'ambitos' => ServicioReglas::AMBITOS,
            'metodos_tarifario' => TarifarioReglas::METODOS,
            'tipos_carga' => TipoCarga::orderBy('descripcion')->get(['codigo', 'descripcion', 'restringida', 'prohibida_aerea']),
            'tipos_cliente' => TipoCliente::orderBy('descripcion')->get(['id', 'codigo', 'descripcion']),
            'ciudades' => Ciudad::where('activo', true)->orderBy('id')->get(['id', 'codigo', 'nombre', 'departamento']),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'activo' => ['sometimes', 'boolean'],
            'ambito' => ['sometimes', Rule::in(ServicioReglas::AMBITOS)],
            'q' => ['sometimes', 'string', 'max:80'],
        ]);

        $servicios = Servicio::withCount('tarifarios')
            ->when(isset($filtros['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->when($filtros['ambito'] ?? null, fn ($q, $ambito) => $q->where('ambito', $ambito))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w
                ->where('nombre', 'ilike', "%{$texto}%")->orWhere('codigo', 'ilike', "%{$texto}%")))
            ->orderByDesc('activo')->orderBy('nombre')
            ->get();

        return response()->json(['data' => $servicios->map(fn (Servicio $s) => $this->json($s))]);
    }

    public function show(Servicio $servicio): JsonResponse
    {
        return response()->json(['data' => $this->json($servicio->loadCount('tarifarios'), conHistorial: true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizarCodigo($request);
        $datos = $request->validate(ServicioReglas::reglas(), [], ServicioReglas::atributos());
        $servicio = Servicio::create($datos + array_diff_key(ServicioReglas::defaults(), $datos));

        return response()->json(['data' => $this->json($servicio->fresh()->loadCount('tarifarios'), conHistorial: true)], 201);
    }

    /** Parcial: solo valida y cambia lo que viene. */
    public function update(Request $request, Servicio $servicio): JsonResponse
    {
        $this->normalizarCodigo($request);
        $reglas = collect(ServicioReglas::reglas($servicio->id))->map(fn ($r) => ['sometimes', ...$r])->all();
        $servicio->update($request->validate($reglas, [], ServicioReglas::atributos()));

        return response()->json(['data' => $this->json($servicio->fresh()->loadCount('tarifarios'), conHistorial: true)]);
    }

    private function normalizarCodigo(Request $request): void
    {
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }
    }

    private function json(Servicio $s, bool $conHistorial = false): array
    {
        return [
            'id' => $s->id,
            ...$s->only(array_keys(ServicioReglas::defaults())),
            'factor_volumetrico' => (float) $s->factor_volumetrico,
            'tarifarios_count' => $s->tarifarios_count,
            ...($conHistorial ? ['ultimo_cambio' => UltimoCambio::de($s)] : []),
        ];
    }
}
