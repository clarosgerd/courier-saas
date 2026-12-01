<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Envios\ReglasTransporte;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * StageADMIN · ADM-07 Servicios: categorías de contenido de la empresa (modelo v14).
 *
 * El catálogo global (normal, comestibles, refrigerados, electrónicos, peligrosos, pesado, frágil,
 * animales vivos) define por qué modo puede viajar cada una, qué embalaje y seguro exige; cada
 * empresa lo ajusta: aceptarla o no, si admite aéreo o terrestre, desde qué peso una pieza es
 * PESADO, el plazo máximo del refrigerado por tierra, el largo máximo del frágil por avión y los
 * días de custodia. Las reglas se aplican al registrar cada pieza (`fn_pieza_valida_modo`).
 */
#[Group('ADM-07 Servicios', weight: 7)]
class CategoriaContenidoController extends Controller
{
    /** Tipos de envío, categorías (con los ajustes de la empresa) y artículos restringidos. */
    public function index(): JsonResponse
    {
        return response()->json(['data' => ReglasTransporte::catalogo()]);
    }

    /** Ajustar una categoría para la empresa (null = usar el valor global). */
    public function update(Request $request, string $categoria): JsonResponse
    {
        $categoria = strtoupper($categoria);
        abort_unless(DB::table('categoria_contenido')->where('codigo', $categoria)->exists(), 404);
        $d = $request->validate([
            'aceptada' => ['sometimes', 'nullable', 'boolean'], 'admite_aereo' => ['sometimes', 'nullable', 'boolean'],
            'admite_terrestre' => ['sometimes', 'nullable', 'boolean'], 'peso_minimo_kg' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'plazo_max_horas' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:720'], 'largo_max_aereo_cm' => ['sometimes', 'nullable', 'numeric', 'min:1'],
            'custodia_max_dias' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'], 'notas' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $ahora = now()->format('Y-m-d H:i:s');
        DB::table('categoria_contenido_empresa')->updateOrInsert(['categoria' => $categoria], $d + ['updated_at' => $ahora, 'created_at' => $ahora]);

        return response()->json(['data' => collect(ReglasTransporte::catalogo()['categorias'])->firstWhere('codigo', $categoria)]);
    }
}
