<?php

namespace App\Livewire\StageBack\Empresas;

use Livewire\Attributes\Layout;
use Livewire\Component;

/** Placeholder -- el wizard de 4 pasos se construye en el paso 5 del plan. */
#[Layout('components.layouts.stageback')]
class CrearWizard extends Component
{
    public function render()
    {
        return view('livewire.stage-back.empresas.crear-wizard');
    }
}
