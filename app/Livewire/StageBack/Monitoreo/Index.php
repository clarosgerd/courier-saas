<?php

namespace App\Livewire\StageBack\Monitoreo;

use Livewire\Attributes\Layout;
use Livewire\Component;

/** Placeholder -- BCK-03 se construye en el paso 7 del plan. */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public function render()
    {
        return view('livewire.stage-back.monitoreo.index');
    }
}
