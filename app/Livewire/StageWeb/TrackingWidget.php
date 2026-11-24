<?php

namespace App\Livewire\StageWeb;

use App\Support\Publico\TrackingPublicoResolver;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Isla reactiva de StageWeb -- llama a `TrackingPublicoResolver` directo (mismo que
 * `PublicController::tracking()`), nunca por HTTP interno.
 */
class TrackingWidget extends Component
{
    /** `?guia=…` en la URL: el {enlace} de las notificaciones de WhatsApp (ADM-15) abre ya rastreado. */
    #[Url(as: 'guia')]
    public string $numero = '';

    public function mount(): void
    {
        if (trim($this->numero) !== '') {
            $this->rastrear();
        }
    }

    public ?array $resultado = null;

    public ?string $error = null;

    public function rastrear(): void
    {
        $this->error = null;
        $this->resultado = null;

        if (! trim($this->numero)) {
            $this->error = 'Ingresá un número de guía o de pieza.';

            return;
        }

        $this->resultado = (new TrackingPublicoResolver)->buscar($this->numero);

        if (! $this->resultado) {
            $this->error = 'No se encontró ninguna guía o pieza con ese número.';
        }
    }

    public function render()
    {
        return view('livewire.stage-web.tracking-widget');
    }
}
