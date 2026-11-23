<?php

namespace App\Livewire\StageBack\Monitoreo;

use App\Actions\CalcularUsoEmpresaAction;
use App\Actions\EvaluarSaludEmpresaAction;
use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * BCK-03. Reusa `CalcularUsoEmpresaAction`/`EvaluarSaludEmpresaAction` tal cual, una vez por
 * empresa -- nunca se llama a `EmpresaController::uso()/salud()` por HTTP, se llama directo a los
 * Actions, igual que hacen esos endpoints.
 *
 * v1 limitado a lo que el backend ya calcula (uso del mes + excedente, alcanzabilidad de BD,
 * fallos 24h/total). La spec marca BCK-03 como F2 con mucho más (gráfico por hora, colas
 * pendientes, semáforo) -- eso es una iteración futura, no de esta entrega.
 */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public function refrescar(): void
    {
        // No-op a propósito -- cualquier acción de Livewire ya fuerza un re-render, que vuelve a
        // llamar a los Actions de uso/salud con datos frescos.
    }

    public function render()
    {
        $filas = Tenant::with('plan')->orderBy('name')->get()->map(fn (Tenant $tenant) => [
            'tenant' => $tenant,
            'uso' => (new CalcularUsoEmpresaAction)->handle($tenant),
            'salud' => (new EvaluarSaludEmpresaAction)->handle($tenant),
        ]);

        return view('livewire.stage-back.monitoreo.index', ['filas' => $filas]);
    }
}
