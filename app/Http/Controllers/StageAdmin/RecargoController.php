<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Recargo;
use App\Models\RecargoVigencia;
use App\Support\Tarifas\RecargoCondicion;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-09 Recargos (solo admin). Los aplica `TarifaResolver` al cotizar y al crear una
 * guía (cada recargo queda como un cargo de la guía con su código).
 *
 * Valor: fijo (`valor`), o por vigencias (`usa_vigencias`, ej. combustible): `POST /vigencias`
 * agrega una nueva y cierra la anterior el día previo -- el historial queda para el gráfico.
 * Sin borrar: un recargo ya cobrado figura por su código en guías viejas; se desactiva.
 */
#[Group('ADM-09 Recargos', weight: 9)]
class RecargoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate(['activo' => ['sometimes', 'boolean']]);

        $recargos = Recargo::query()
            ->when(isset($filtros['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->orderByDesc('activo')->orderBy('codigo')
            ->get();

        return response()->json(['data' => $recargos->map(fn (Recargo $r) => $this->json($r))]);
    }

    public function show(Recargo $recargo): JsonResponse
    {
        return response()->json(['data' => $this->json($recargo, detalle: true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizarCodigo($request);
        $datos = $request->validate($this->reglas(), $this->mensajes());
        $this->exigirPorcentajeValido($datos['tipo'], $datos['valor']);
        $datos['condicion'] = RecargoCondicion::normalizar($datos['condicion'] ?? null);

        $recargo = Recargo::create($datos + ['minimo' => 0, 'activo' => true, 'usa_vigencias' => false]);

        return response()->json(['data' => $this->json($recargo->fresh(), detalle: true)], 201);
    }

    /** Parcial. Con vigencias, `valor` queda como respaldo: el que manda es el de la vigencia actual. */
    public function update(Request $request, Recargo $recargo): JsonResponse
    {
        $this->normalizarCodigo($request);
        $reglas = collect($this->reglas($recargo->id))->map(fn ($r, $campo) => str_starts_with($campo, 'condicion') ? $r : ['sometimes', ...$r])->all();
        $datos = $request->validate($reglas, $this->mensajes());
        $this->exigirPorcentajeValido($datos['tipo'] ?? $recargo->tipo, $datos['valor'] ?? $recargo->valor);
        if (array_key_exists('condicion', $datos)) {
            $datos['condicion'] = RecargoCondicion::normalizar($datos['condicion']);
        }

        $recargo->update($datos);

        return response()->json(['data' => $this->json($recargo->fresh(), detalle: true)]);
    }

    /**
     * Nueva vigencia (ej. el combustible sube desde el lunes): cierra la abierta el día anterior y
     * pasa el recargo a "usa vigencias". Tiene que empezar después de la última que haya.
     */
    public function agregarVigencia(Request $request, Recargo $recargo): JsonResponse
    {
        $datos = $request->validate([
            'valor' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'vigente_desde' => ['required', 'date'],
        ], [], ['vigente_desde' => 'vigente desde']);
        $desde = Carbon::parse($datos['vigente_desde'])->startOfDay();

        $this->exigirPorcentajeValido($recargo->tipo, $datos['valor']);

        $ultima = $recargo->vigencias()->orderByDesc('vigente_desde')->first();
        if ($ultima && $desde->lte($ultima->vigente_desde)) {
            throw ValidationException::withMessages(['vigente_desde' => 'Tiene que empezar después de la última vigencia ('.$ultima->vigente_desde->format('d/m/Y').').']);
        }

        DB::transaction(function () use ($recargo, $ultima, $desde, $datos, $request) {
            if ($ultima && ($ultima->vigente_hasta === null || $ultima->vigente_hasta->gte($desde))) {
                $ultima->update(['vigente_hasta' => $desde->copy()->subDay()->toDateString()]);
            }
            $recargo->vigencias()->create(['valor' => $datos['valor'], 'vigente_desde' => $desde->toDateString(), 'created_by' => $request->user()->id]);
            $recargo->update(['usa_vigencias' => true]);
        });

        activity()->performedOn($recargo)->causedBy($request->user())->event('vigencia')
            ->log("Nueva vigencia: {$datos['valor']} desde ".$desde->format('d/m/Y'));

        return response()->json(['data' => $this->json($recargo->fresh(), detalle: true)], 201);
    }

    private function reglas(?int $ignorarId = null): array
    {
        return [
            'codigo' => ['required', 'string', 'max:12', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('recargo', 'codigo')->ignore($ignorarId)],
            'nombre' => ['required', 'string', 'max:80'],
            'tipo' => ['required', Rule::in(['PORCENTAJE', 'MONTO'])],
            'valor' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'minimo' => ['numeric', 'min:0', 'max:99999999'],
            'activo' => ['boolean'],
            ...RecargoCondicion::reglas(),
        ];
    }

    private function mensajes(): array
    {
        return [
            'codigo.regex' => 'El código va en mayúsculas, números, guion o guion bajo (ej. COMB, ZONA_EXT).',
            'codigo.unique' => 'Ya hay un recargo con ese código.',
            'condicion.array' => 'Condición no soportada. Se puede usar: largo_cm_mayor, peso_kg_mayor, dia_semana, solo_cod, sobre.',
        ];
    }

    private function exigirPorcentajeValido(string $tipo, mixed $valor): void
    {
        if ($tipo === 'PORCENTAJE' && (float) $valor > 100) {
            throw ValidationException::withMessages(['valor' => 'Un porcentaje no puede pasar de 100.']);
        }
    }

    private function normalizarCodigo(Request $request): void
    {
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }
    }

    private function json(Recargo $r, bool $detalle = false): array
    {
        $json = [
            'id' => $r->id,
            'codigo' => $r->codigo,
            'nombre' => $r->nombre,
            'tipo' => $r->tipo,
            'valor' => (float) $r->valor,
            'valor_vigente' => $r->valorVigente(),
            'minimo' => (float) $r->minimo,
            'usa_vigencias' => $r->usa_vigencias,
            'condicion' => $r->condicion,
            'condicion_texto' => RecargoCondicion::describir($r->condicion),
            'activo' => $r->activo,
        ];

        if ($detalle) {
            $json['vigencias'] = $r->vigencias()->orderBy('vigente_desde')->get()->map(fn (RecargoVigencia $v) => [
                'valor' => (float) $v->valor,
                'vigente_desde' => $v->vigente_desde->toDateString(),
                'vigente_hasta' => $v->vigente_hasta?->toDateString(),
            ])->values();
            $json['ultimo_cambio'] = UltimoCambio::de($r);
        }

        return $json;
    }
}
