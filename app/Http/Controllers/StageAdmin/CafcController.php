<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Cafc;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-13 Facturación → Códigos SIN → Contingencia (CAFC): los talonarios de facturas
 * manuales que el SIN autorizó a la empresa (código CAFC y rango de números), para cuando no se
 * puede facturar en línea. Las facturas manuales se registran desde la ficha de cada factura
 * pendiente y se regularizan solas en ERPbo.
 *
 * Un talonario con facturas registradas no se borra (se desactiva) ni se le achica el rango por
 * debajo de los números usados.
 */
#[Group('ADM-13 Facturación ERPbo', weight: 13)]
class CafcController extends Controller
{
    private const MENSAJES = ['codigo.regex' => 'El código CAFC son letras y números (como lo dio el SIN).'];

    public function index(): JsonResponse
    {
        return response()->json(['data' => Cafc::with('sucursal:id,abreviatura,name')->orderByDesc('activo')->orderBy('codigo')->get()->map->json()->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $cafc = Cafc::create($this->normalizar($request->validate([
            'codigo' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,50}$/', Rule::unique('cafc', 'codigo')],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:150'],
            'sucursal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')],
            'numero_desde' => ['required', 'integer', 'min:1'],
            'numero_hasta' => ['required', 'integer', 'min:1', 'max:999999999'],
            'activo' => ['sometimes', 'boolean'],
        ], self::MENSAJES)));

        return response()->json(['data' => $cafc->load('sucursal')->json()], 201);
    }

    public function update(Request $request, Cafc $cafc): JsonResponse
    {
        $d = $this->normalizar($request->validate([
            'codigo' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{6,50}$/', Rule::unique('cafc', 'codigo')->ignore($cafc->id)],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:150'],
            'sucursal_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')],
            'numero_desde' => ['sometimes', 'integer', 'min:1'],
            'numero_hasta' => ['sometimes', 'integer', 'min:1', 'max:999999999'],
            'activo' => ['sometimes', 'boolean'],
        ], self::MENSAJES), $cafc);
        $usados = $cafc->facturas();
        if (isset($d['codigo']) && $d['codigo'] !== $cafc->codigo && $usados->exists()) {
            throw ValidationException::withMessages(['codigo' => 'Ya hay facturas registradas con este código: no se puede cambiar.']);
        }
        $min = (clone $usados)->min('numero_cafc');
        $max = (clone $usados)->max('numero_cafc');
        if ($min !== null && (($d['numero_desde'] ?? $cafc->numero_desde) > $min || ($d['numero_hasta'] ?? $cafc->numero_hasta) < $max)) {
            throw ValidationException::withMessages(['numero_desde' => "El rango tiene que incluir los números ya usados ({$min} a {$max})."]);
        }
        $cafc->update($d);

        return response()->json(['data' => $cafc->fresh('sucursal')->json()]);
    }

    public function destroy(Cafc $cafc): JsonResponse
    {
        if ($cafc->facturas()->exists()) {
            throw ValidationException::withMessages(['cafc' => 'Tiene facturas registradas: desactivalo en vez de borrarlo.']);
        }
        $cafc->delete();

        return response()->json(null, 204);
    }

    /** Código en mayúsculas y rango ordenado. */
    private function normalizar(array $d, ?Cafc $cafc = null): array
    {
        if (isset($d['codigo'])) {
            $d['codigo'] = strtoupper($d['codigo']);
        }
        if (($d['numero_hasta'] ?? $cafc?->numero_hasta) < ($d['numero_desde'] ?? $cafc?->numero_desde)) {
            throw ValidationException::withMessages(['numero_hasta' => 'El último número no puede ser menor que el primero.']);
        }

        return $d;
    }
}
