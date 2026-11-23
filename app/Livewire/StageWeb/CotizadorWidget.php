<?php

namespace App\Livewire\StageWeb;

use App\Models\Servicio;
use App\Support\Publico\CotizacionPublicaResolver;
use Livewire\Component;

/**
 * Isla reactiva de StageWeb -- llama a `CotizacionPublicaResolver` directo (mismo que
 * `PublicController::quote()`), nunca por HTTP interno.
 *
 * `TarifaResolver::resolverTarifario()` no puede resolver NINGUNA tarifa sin un `servicio_id`
 * (sin cliente logueado no hay `tarifario_id` de override) -- hace falta que el visitante elija
 * el servicio, igual que ya exige `PublicEndpointsTest.php` contra el endpoint JSON.
 */
class CotizadorWidget extends Component
{
    public string $originCity = '';

    public string $destinationCity = '';

    public ?int $servicioId = null;

    public ?float $weightKg = null;

    public ?array $resultado = null;

    public ?string $error = null;

    public function cotizar(): void
    {
        $this->error = null;
        $this->resultado = null;

        if (! trim($this->originCity) || ! trim($this->destinationCity) || ! $this->servicioId) {
            $this->error = 'Completá origen, destino y el servicio.';

            return;
        }

        $this->resultado = (new CotizacionPublicaResolver)->cotizar([
            'origin_city' => $this->originCity,
            'destination_city' => $this->destinationCity,
            'servicio_id' => $this->servicioId,
            'weight_kg' => $this->weightKg,
        ]);
    }

    public function render()
    {
        return view('livewire.stage-web.cotizador-widget', [
            'servicios' => Servicio::where('visible_cliente', true)->where('activo', true)->orderBy('nombre')->get(),
        ]);
    }
}
