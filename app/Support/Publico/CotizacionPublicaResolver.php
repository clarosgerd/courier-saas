<?php

namespace App\Support\Publico;

use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Support\Guias\ResuelveUbicacionGuia;
use App\Support\Tarifas\TarifaResolver;

/**
 * Extraído de `PublicController::quote()` (T52) para que el endpoint JSON y las islas Livewire de
 * StageWeb (F3, cotizador embebido) llamen exactamente la misma lógica -- cero cambio de
 * comportamiento, `PublicEndpointsTest.php` es la regresión que lo confirma.
 */
class CotizacionPublicaResolver
{
    /**
     * @param  array{origin_city: string, destination_city: string, cliente_id?: ?int, servicio_id?: ?int, weight_kg?: ?float, length_cm?: ?float, width_cm?: ?float, height_cm?: ?float}  $data
     * @return array{origin_city: string, destination_city: string, price: ?float, tiene_tarifa_configurada: bool}
     */
    public function cotizar(array $data): array
    {
        $ubicacion = new ResuelveUbicacionGuia;

        $guiaSinGuardar = new Guia([
            'cliente_id' => $data['cliente_id'] ?? null,
            'servicio_id' => $data['servicio_id'] ?? null,
            'ciudad_origen_id' => $ubicacion->ciudadId($data['origin_city'], 'cotizador'),
            'ciudad_destino_id' => $ubicacion->ciudadId($data['destination_city'], 'cotizador'),
        ]);
        $guiaSinGuardar->setRelation('piezas', collect([new Pieza([
            'peso_kg' => $data['weight_kg'] ?? null,
            'largo_cm' => $data['length_cm'] ?? null,
            'ancho_cm' => $data['width_cm'] ?? null,
            'alto_cm' => $data['height_cm'] ?? null,
        ])]));
        if (! empty($data['cliente_id'])) {
            $guiaSinGuardar->setRelation('cliente', Cliente::find($data['cliente_id']));
        }

        $calculo = (new TarifaResolver)->resolve($guiaSinGuardar);
        $precio = $calculo['flete'] > 0 ? $calculo['flete'] + $calculo['recargos'] : null;

        return [
            'origin_city' => $data['origin_city'],
            'destination_city' => $data['destination_city'],
            'price' => $precio,
            'tiene_tarifa_configurada' => $precio !== null,
        ];
    }
}
