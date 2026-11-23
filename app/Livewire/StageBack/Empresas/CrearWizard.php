<?php

namespace App\Livewire\StageBack\Empresas;

use App\Actions\CrearEmpresaAction;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * BCK-02 (alta, 4 pasos). Reusa `CrearEmpresaAction` tal cual -- nunca se
 * llama a `EmpresaController::store()` por HTTP, se llama directo al
 * Action, igual que hace el controller.
 *
 * Los 4 pasos son Datos/Plan/Administrador/Confirmación -- la spec de
 * pantallas (BCK-02) menciona un paso "Primera sucursal" que no tiene
 * backend hoy (`CrearEmpresaAction` no crea ninguna sucursal), así que no
 * se fabrica un paso sin nada real detrás.
 */
#[Layout('components.layouts.stageback')]
class CrearWizard extends Component
{
    public int $paso = 1;

    public string $name = '';

    public string $slug = '';

    public string $customDomain = '';

    public ?int $planId = null;

    public string $status = 'trial';

    public string $adminNombre = '';

    public string $adminEmail = '';

    public ?string $error = null;

    /** @var ?array{tenant: Tenant, dominio: string, admin: User, password_temporal: string} */
    public ?array $resultado = null;

    public function siguiente(): void
    {
        $this->validate($this->reglasDelPaso($this->paso));
        $this->paso++;
    }

    public function anterior(): void
    {
        $this->paso--;
    }

    public function confirmar(): void
    {
        $this->error = null;
        $this->validate($this->reglasCompletas());

        try {
            $this->resultado = (new CrearEmpresaAction)->handle([
                'name' => $this->name,
                'slug' => $this->slug,
                'plan_id' => $this->planId,
                'status' => $this->status,
                'custom_domain' => $this->customDomain ?: null,
                'admin_nombre' => $this->adminNombre,
                'admin_email' => $this->adminEmail,
            ]);
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    public function messages(): array
    {
        return CrearEmpresaAction::messages();
    }

    private function reglasCompletas(): array
    {
        $reglas = CrearEmpresaAction::rules();

        return [
            'name' => $reglas['name'],
            'slug' => $reglas['slug'],
            'customDomain' => $reglas['custom_domain'],
            'planId' => $reglas['plan_id'],
            'status' => $reglas['status'],
            'adminNombre' => $reglas['admin_nombre'],
            'adminEmail' => $reglas['admin_email'],
        ];
    }

    private function reglasDelPaso(int $paso): array
    {
        $campos = match ($paso) {
            1 => ['name', 'slug', 'customDomain'],
            2 => ['planId', 'status'],
            3 => ['adminNombre', 'adminEmail'],
            default => [],
        };

        return array_intersect_key($this->reglasCompletas(), array_flip($campos));
    }

    public function render()
    {
        return view('livewire.stage-back.empresas.crear-wizard', ['planes' => Plan::orderBy('name')->get()]);
    }
}
