<?php

namespace App\Livewire\StageBack\Empresas;

use App\Actions\ActualizarEmpresaAction;
use App\Actions\ReactivarEmpresaAction;
use App\Actions\SuspenderEmpresaAction;
use App\Models\Plan;
use App\Models\Tenant;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

/**
 * BCK-02 (ficha). Reusa las mismas Actions que `EmpresaController` --
 * nunca se llama al controller por HTTP, se llama directo al Action, igual
 * que hace el controller.
 */
#[Layout('components.layouts.stageback')]
class Show extends Component
{
    public Tenant $tenant;

    public bool $editando = false;

    public string $name = '';

    public ?int $planId = null;

    public string $customDomain = '';

    public ?string $error = null;

    public function mount(Tenant $tenant): void
    {
        $this->tenant = $tenant->load('plan');
    }

    public function editar(): void
    {
        $this->name = $this->tenant->name ?? '';
        $this->planId = $this->tenant->plan_id;
        $this->customDomain = $this->tenant->custom_domain ?? '';
        $this->editando = true;
    }

    public function guardar(): void
    {
        $data = $this->validate([
            'name' => ActualizarEmpresaAction::rules()['name'],
            'planId' => ActualizarEmpresaAction::rules()['plan_id'],
            'customDomain' => ActualizarEmpresaAction::rules()['custom_domain'],
        ], [], ['planId' => 'plan', 'customDomain' => 'dominio propio']);

        $this->tenant = (new ActualizarEmpresaAction)->handle($this->tenant, [
            'name' => $data['name'],
            'plan_id' => $data['planId'],
            'custom_domain' => $data['customDomain'] ?: null,
        ])->load('plan');

        $this->editando = false;
    }

    public function suspender(): void
    {
        $this->accionDeEstado(fn () => (new SuspenderEmpresaAction)->handle($this->tenant));
    }

    public function reactivar(): void
    {
        $this->accionDeEstado(fn () => (new ReactivarEmpresaAction)->handle($this->tenant));
    }

    private function accionDeEstado(\Closure $accion): void
    {
        $this->error = null;

        try {
            $this->tenant = $accion()->load('plan');
        } catch (ValidationException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function render()
    {
        return view('livewire.stage-back.empresas.show', [
            'planes' => Plan::orderBy('name')->get(),
            // orderByDesc('id') como desempate de created_at -- dos cambios seguidos pueden
            // compartir el mismo segundo, y 'id' es el único orden que no depende del reloj.
            'historial' => Activity::forSubject($this->tenant)->orderByDesc('created_at')->orderByDesc('id')->get(),
        ]);
    }
}
