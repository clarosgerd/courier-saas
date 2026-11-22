<?php

namespace App\Livewire\StageBack\Catalogos;

use Livewire\Attributes\Layout;
use Livewire\Component;

/** Placeholder -- BCK-04 se construye en el paso 6 del plan. */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public function render()
    {
        return view('livewire.stage-back.catalogos.index');
    }
}
