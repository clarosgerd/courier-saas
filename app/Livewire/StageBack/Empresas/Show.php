<?php

namespace App\Livewire\StageBack\Empresas;

use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** Placeholder -- BCK-02 (ficha) se construye en el paso 4 del plan. */
#[Layout('components.layouts.stageback')]
class Show extends Component
{
    public Tenant $tenant;

    public function mount(Tenant $tenant): void
    {
        $this->tenant = $tenant->load('plan');
    }

    public function render()
    {
        return view('livewire.stage-back.empresas.show');
    }
}
