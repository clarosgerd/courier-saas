<?php

namespace App\Livewire\StageBack\Empresas;

use App\Models\Tenant;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * BCK-01. Reusa la misma query que `EmpresaController::index()` (API) --
 * nunca se llama al controller por HTTP desde acá, se llama directo al
 * modelo, igual que hace el controller.
 *
 * v1: solo lo que el backend ya tiene (nombre, sigla, plan, estado, fecha
 * de alta) -- sucursales/usuarios/guías del mes por fila (que pide la spec)
 * quedan para cuando exista una agregación cacheada por tenant; abrir una
 * conexión a cada BD de tenant por fila de una tabla con filtro en vivo
 * sería caro. Sin botón "entrar como soporte" (decisión del usuario,
 * fase aparte).
 */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public string $busqueda = '';

    public string $estado = '';

    public function render()
    {
        $empresas = Tenant::with('plan')
            ->when($this->busqueda, fn ($q) => $q->where('name', 'ilike', "%{$this->busqueda}%"))
            ->when($this->estado, fn ($q) => $q->where('status', $this->estado))
            ->orderByDesc('created_at')
            ->get(['id', 'name', 'slug', 'custom_domain', 'plan_id', 'status', 'created_at']);

        return view('livewire.stage-back.empresas.index', ['empresas' => $empresas]);
    }
}
