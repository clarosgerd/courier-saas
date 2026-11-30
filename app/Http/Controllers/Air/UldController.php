<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Contenedor;
use App\Models\Pieza;
use App\Models\Vuelo;
use App\Support\Air\ArmadoUld;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageAIR · AIR-05 Armado de ULD (escritorio + lector).
 *
 * ULD activo: código (el de la aerolínea, p. ej. "AKE12345BX", o uno generado), tipo pallet o
 * contenedor, tara y peso máximo. Se leen las piezas de las AWB confirmadas en el vuelo, con la
 * barra de peso acumulado (tara + piezas) que nunca pasa el máximo. "Cerrar ULD" con precinto.
 */
#[Group('AIR-05 Armado de ULD', weight: 5)]
class UldController extends Controller
{
    public function __construct(private ArmadoUld $armado) {}

    /** Los ULD del vuelo. */
    public function index(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.uld', $vuelo->origen_id);

        return response()->json(['data' => Contenedor::where('vuelo_id', $vuelo->id)->where('tipo', 'ULD')->orderBy('id')->get()->map(fn ($c) => $this->armado->json($c))]);
    }

    public function store(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirPermisoEnSucursal($request, 'aire.uld', $vuelo->origen_id);
        $d = $request->validate([
            /** Sin código, se genera "ULD-BX201-1201-1". */
            'codigo' => ['nullable', 'string', 'max:30'],
            'uld_tipo' => ['required', Rule::in(['PALLET', 'CONTENEDOR'])],
            'tara_kg' => ['required', 'numeric', 'min:0'], 'peso_max_kg' => ['required', 'numeric', 'gt:tara_kg'],
        ]);

        return response()->json(['data' => $this->armado->json($this->armado->crear($vuelo, $d, $request->user()))], 201);
    }

    public function show(Request $request, int $uld): JsonResponse
    {
        return response()->json(['data' => $this->armado->json($this->uld($request, $uld))]);
    }

    /** Leer una pieza: `resultado` OK o DUPLICADA (422 si es de otra AWB, desconocida o no entra por peso). */
    public function leer(Request $request, int $uld): JsonResponse
    {
        $c = $this->uld($request, $uld);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:60']]);

        return response()->json(['data' => $this->armado->leer($c, $d['codigo'], $request->user())]);
    }

    public function quitar(Request $request, int $uld, string $pieza): JsonResponse
    {
        $c = $this->uld($request, $uld);

        return response()->json(['data' => $this->armado->quitar($c, Pieza::findOrFail($pieza), $request->user())]);
    }

    /** "Cerrar ULD" con precinto: fija el peso bruto. */
    public function cerrar(Request $request, int $uld): JsonResponse
    {
        $c = $this->uld($request, $uld);
        $d = $request->validate(['precinto' => ['required', 'string', 'max:30']]);

        return response()->json(['data' => $this->armado->cerrar($c, $d['precinto'])]);
    }

    private function uld(Request $request, int $id): Contenedor
    {
        $c = Contenedor::where('tipo', 'ULD')->whereNotNull('vuelo_id')->findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'aire.uld', $c->sucursal_origen_id);

        return $c;
    }
}
