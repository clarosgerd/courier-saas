<?php

namespace App\Livewire\StageBack\Planes;

use App\Models\Plan;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * StageBACK -- planes de la plataforma. Sin cobro (fuera de esta versión según la spec): un plan
 * fija lo incluido (guías/mes) y los precios de referencia que mide `CalcularUsoEmpresaAction`.
 * No se borran planes con empresas: se desactivan (dejan de ofrecerse en landing/registro).
 */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    /** null = cerrado, 0 = nuevo, >0 = editando */
    public ?int $editandoId = null;

    public array $form = [];

    public ?string $error = null;

    public function nuevo(): void
    {
        $this->resetValidation();
        $this->form = [
            'name' => '', 'descripcion' => '', 'monthly_price' => '', 'included_shipments' => '',
            'extra_shipment_price' => '', 'caracteristicas' => '', 'activo' => true, 'publico' => true,
            'orden' => (int) Plan::max('orden') + 1,
        ];
        $this->editandoId = 0;
    }

    public function editar(int $id): void
    {
        $this->resetValidation();
        $plan = Plan::findOrFail($id);
        $this->form = [
            'name' => $plan->name, 'descripcion' => $plan->descripcion ?? '',
            'monthly_price' => (float) $plan->monthly_price, 'included_shipments' => $plan->included_shipments,
            'extra_shipment_price' => (float) $plan->extra_shipment_price,
            'caracteristicas' => implode("\n", $plan->caracteristicas()),
            'activo' => $plan->activo, 'publico' => $plan->publico, 'orden' => $plan->orden,
        ];
        $this->editandoId = $id;
    }

    public function cerrar(): void
    {
        $this->editandoId = null;
    }

    public function guardar(): void
    {
        $datos = $this->validate([
            'form.name' => ['required', 'string', 'max:60'],
            'form.descripcion' => ['nullable', 'string', 'max:255'],
            'form.monthly_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'form.included_shipments' => ['required', 'integer', 'min:0', 'max:10000000'],
            'form.extra_shipment_price' => ['required', 'numeric', 'min:0', 'max:999999'],
            'form.caracteristicas' => ['nullable', 'string', 'max:2000'],
            'form.activo' => ['boolean'],
            'form.publico' => ['boolean'],
            'form.orden' => ['required', 'integer', 'min:0', 'max:999'],
        ], [], [
            'form.name' => 'nombre', 'form.monthly_price' => 'precio mensual', 'form.included_shipments' => 'guías incluidas',
            'form.extra_shipment_price' => 'precio por guía extra', 'form.orden' => 'orden',
        ])['form'];

        $datos['features'] = collect(preg_split('/\R/', $datos['caracteristicas'] ?? ''))->map(fn ($l) => trim($l))->filter()->values()->all();
        $datos['descripcion'] = $datos['descripcion'] ?: null;
        unset($datos['caracteristicas']);

        $this->editandoId ? Plan::findOrFail($this->editandoId)->update($datos) : Plan::create($datos);
        $this->editandoId = null;
    }

    public function alternarActivo(int $id): void
    {
        $plan = Plan::findOrFail($id);
        $plan->update(['activo' => ! $plan->activo]);
    }

    public function eliminar(int $id): void
    {
        $this->error = null;
        $plan = Plan::withCount('tenants')->findOrFail($id);
        if ($plan->tenants_count > 0) {
            $this->error = "«{$plan->name}» tiene {$plan->tenants_count} empresa(s): desactivalo en lugar de eliminarlo.";

            return;
        }
        $plan->delete();
    }

    public function render()
    {
        return view('livewire.stage-back.planes.index', [
            'planes' => Plan::withCount('tenants')->orderBy('orden')->orderBy('name')->get(),
        ]);
    }
}
