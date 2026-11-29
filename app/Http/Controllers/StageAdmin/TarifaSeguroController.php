<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\TarifaSeguro;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * StageADMIN · ADM-07 Tarifas de seguro por categoría (ELECTRONICO, FRAGIL, GENERAL): tasa sobre el
 * valor declarado, prima mínima, valor máximo asegurable y aseguradora. Una por categoría.
 */
#[Group('ADM-07 Servicios y tarifas', weight: 7)]
class TarifaSeguroController extends Controller
{
    public const CATEGORIAS = ['ELECTRONICO', 'FRAGIL', 'GENERAL'];

    public function index(): JsonResponse
    {
        $vigentes = TarifaSeguro::where('activa', true)->get()->keyBy('categoria');

        return response()->json(['data' => collect(self::CATEGORIAS)->map(fn ($c) => ['categoria' => $c] + ($vigentes[$c] ?? null
            ? $this->json($vigentes[$c]) : ['configurada' => false]))->values()]);
    }

    /** Crea o cambia la tarifa de la categoría (una por categoría; queda en la auditoría). */
    public function update(Request $request, string $categoria): JsonResponse
    {
        abort_unless(in_array($categoria, self::CATEGORIAS, true), 404);
        $d = $request->validate([
            /** Fracción del valor declarado: 0,015 = 1,5 %. */
            'tasa' => ['required', 'numeric', 'gt:0', 'max:1'],
            'prima_minima' => ['sometimes', 'numeric', 'min:0', 'max:99999'],
            'valor_max_asegurable' => ['nullable', 'numeric', 'gt:0'],
            'aseguradora' => ['nullable', 'string', 'max:120'],
        ]);
        $t = TarifaSeguro::updateOrCreate(['categoria' => $categoria], ['activa' => true, 'prima_minima' => 0] + $d);

        return response()->json(['data' => ['categoria' => $categoria] + $this->json($t)]);
    }

    private function json(TarifaSeguro $t): array
    {
        return ['configurada' => true, 'tasa' => (float) $t->tasa, 'tasa_pct' => round((float) $t->tasa * 100, 2), 'prima_minima' => (float) $t->prima_minima,
            'valor_max_asegurable' => $t->valor_max_asegurable !== null ? (float) $t->valor_max_asegurable : null, 'aseguradora' => $t->aseguradora];
    }
}
