<?php

namespace App\Livewire\Empresa\Servicios;

use App\Models\Servicio;
use App\Models\TipoCarga;
use App\Support\Tarifas\ServicioReglas;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * StageADMIN · ADM-07 Servicios. Tabla + formulario en panel lateral, por secciones como pide la
 * spec. Sin borrar: un servicio ya puede estar en guías (`guia.servicio_id`), se desactiva.
 */
#[Layout('components.layouts.empresa', ['title' => 'Servicios'])]
class Index extends Component
{
    /** null = panel cerrado, 0 = nuevo, >0 = editando ese id */
    public ?int $editandoId = null;

    public array $form = [];

    public function nuevo(): void
    {
        $this->resetValidation();
        $this->form = self::valoresPorDefecto();
        $this->editandoId = 0;
    }

    public function editar(int $id): void
    {
        $this->resetValidation();
        $servicio = Servicio::findOrFail($id);
        $this->form = array_merge(self::valoresPorDefecto(), array_map(fn ($v) => $v ?? '', $servicio->only(array_keys(self::valoresPorDefecto()))));
        $this->form['factor_volumetrico'] = (float) $servicio->factor_volumetrico;
        $this->editandoId = $id;
    }

    public function cerrar(): void
    {
        $this->editandoId = null;
    }

    public function guardar(): void
    {
        $this->form['codigo'] = strtoupper(trim((string) ($this->form['codigo'] ?? '')));
        $datos = $this->validate($this->rules(), [], $this->atributos())['form'];
        $datos['tipo_carga'] = $datos['tipo_carga'] ?: null;
        $datos['horas_compromiso'] = $datos['horas_compromiso'] === '' ? null : $datos['horas_compromiso'];

        if ($this->editandoId) {
            Servicio::findOrFail($this->editandoId)->update($datos);
        } else {
            Servicio::create($datos);
        }

        $this->editandoId = null;
    }

    public function alternarActivo(int $id): void
    {
        $servicio = Servicio::findOrFail($id);
        $servicio->update(['activo' => ! $servicio->activo]);
    }

    // Reglas y defaults compartidos con la API de StageADMIN (`ServicioReglas`).
    protected function rules(): array
    {
        return ServicioReglas::conPrefijo(ServicioReglas::reglas($this->editandoId ?: null), 'form');
    }

    private function atributos(): array
    {
        return ServicioReglas::conPrefijo(ServicioReglas::atributos(), 'form');
    }

    /** Los inputs del formulario trabajan con '' en vez de null. */
    private static function valoresPorDefecto(): array
    {
        return array_map(fn ($v) => $v ?? '', ServicioReglas::defaults());
    }

    public function render()
    {
        return view('livewire.empresa.servicios.index', [
            'servicios' => Servicio::withCount('tarifarios')->orderBy('nombre')->get(),
            'tiposCarga' => TipoCarga::orderBy('descripcion')->get(),
            'editando' => $this->editandoId ? Servicio::find($this->editandoId) : null,
        ]);
    }
}
