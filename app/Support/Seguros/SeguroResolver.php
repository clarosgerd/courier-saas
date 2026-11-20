<?php

namespace App\Support\Seguros;

use App\Models\TarifaSeguro;
use Illuminate\Validation\ValidationException;

/**
 * Calcula la prima del seguro opcional por guía (sección 8 del .sql) a
 * partir de `tarifa_seguro`. Mismo criterio que `TarifaResolver` (fase 3):
 * el servidor es la fuente de verdad del cálculo, nunca se confía en una
 * tasa/prima que venga del cliente.
 */
class SeguroResolver
{
    /** @return array{tasa: float, prima: float, aseguradora: ?string} */
    public function calcularPrima(string $categoria, float $valorAsegurado): array
    {
        $tarifa = TarifaSeguro::where('categoria', $categoria)->where('activa', true)->first();

        if (! $tarifa) {
            throw ValidationException::withMessages([
                'seguro.categoria' => ["No hay una tarifa de seguro activa para la categoría {$categoria}."],
            ]);
        }

        if ($tarifa->valor_max_asegurable && $valorAsegurado > (float) $tarifa->valor_max_asegurable) {
            throw ValidationException::withMessages([
                'seguro.valor_asegurado' => ["El valor asegurado supera el máximo permitido para {$categoria} (Bs {$tarifa->valor_max_asegurable})."],
            ]);
        }

        $prima = max(round($valorAsegurado * (float) $tarifa->tasa, 2), (float) $tarifa->prima_minima);

        return ['tasa' => (float) $tarifa->tasa, 'prima' => $prima, 'aseguradora' => $tarifa->aseguradora];
    }
}
