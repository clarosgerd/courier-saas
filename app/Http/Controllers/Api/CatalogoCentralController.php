<?php

namespace App\Http\Controllers\Api;

use App\Actions\SincronizarCatalogoCentralAction;
use App\Http\Controllers\Controller;
use App\Support\CatalogoCentralRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * StageBACK -- catálogos/plantillas realmente centralizados (4.6). El
 * maestro de cada uno vive en central_db (migración central homónima a la
 * de cada tenant); `sincronizar()` lo empuja a todas las empresas vía
 * `SincronizarCatalogoCentralAction`. Sin DELETE a propósito: la
 * sincronización nunca borra del lado del tenant (un código ya puede
 * estar referenciado por FK en datos reales), así que una "baja"
 * centralizada sería engañosa -- queda fuera de esta iteración.
 */
class CatalogoCentralController extends Controller
{
    public function tipos(): JsonResponse
    {
        return response()->json(['data' => array_keys(CatalogoCentralRegistry::TIPOS)]);
    }

    public function index(string $tipo): JsonResponse
    {
        $config = $this->config($tipo);

        return response()->json(['data' => DB::table($tipo)->orderBy($config['pk'])->get()]);
    }

    public function store(Request $request, string $tipo): JsonResponse
    {
        $config = $this->config($tipo);
        $data = $request->validate($this->reglas($tipo, $config));

        DB::table($tipo)->insert($data);

        $clave = array_intersect_key($data, array_flip($config['unique_by']));

        return response()->json(['data' => DB::table($tipo)->where($clave)->first()], 201);
    }

    public function update(Request $request, string $tipo, string $clave): JsonResponse
    {
        $config = $this->config($tipo);
        $data = $request->validate($this->reglas($tipo, $config, paraActualizar: true));

        abort_if(! DB::table($tipo)->where($config['pk'], $clave)->exists(), 404);

        if ($data !== []) {
            DB::table($tipo)->where($config['pk'], $clave)->update($data);
        }

        return response()->json(['data' => DB::table($tipo)->where($config['pk'], $clave)->first()]);
    }

    public function sincronizar(string $tipo, SincronizarCatalogoCentralAction $action): JsonResponse
    {
        $this->config($tipo);

        return response()->json(['data' => $action->handle($tipo)]);
    }

    private function config(string $tipo): array
    {
        return CatalogoCentralRegistry::TIPOS[$tipo] ?? abort(404, "Catálogo desconocido: {$tipo}");
    }

    private function reglas(string $tipo, array $config, bool $paraActualizar = false): array
    {
        $reglas = [];

        foreach ($config['columnas'] as $columna) {
            if ($paraActualizar) {
                $reglas[$columna] = ['sometimes', 'nullable'];

                continue;
            }

            $reglas[$columna] = in_array($columna, $config['unique_by'], true)
                ? ['required', Rule::unique($tipo, $columna)]
                : ['nullable'];
        }

        return $reglas;
    }
}
