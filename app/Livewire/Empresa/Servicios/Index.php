<?php

namespace App\Livewire\Empresa\Servicios;

use App\Models\Servicio;
use App\Models\TipoCarga;
use Illuminate\Validation\Rule;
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

    protected function rules(): array
    {
        return [
            'form.codigo' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('servicio', 'codigo')->ignore($this->editandoId ?: null)],
            'form.nombre' => ['required', 'string', 'max:80'],
            'form.ambito' => ['required', Rule::in(['LOCAL', 'NACIONAL', 'AEREO'])],
            'form.tipo_carga' => ['nullable', Rule::exists('tipo_carga', 'codigo')],
            'form.horas_compromiso' => ['nullable', 'integer', 'min:1', 'max:720'],
            'form.factor_volumetrico' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'form.admite_seguro' => ['boolean'],
            'form.exige_foto_recojo' => ['boolean'],
            'form.exige_doc_entrega' => ['boolean'],
            'form.permite_ventana_entrega' => ['boolean'],
            'form.permite_cambio_fecha' => ['boolean'],
            'form.permite_cambio_lugar' => ['boolean'],
            'form.cambio_lugar_requiere_aprobacion' => ['boolean'],
            'form.permite_autorizado' => ['boolean'],
            'form.max_dias_reprogramar' => ['required', 'integer', 'min:0', 'max:60'],
            'form.visible_cliente' => ['boolean'],
            'form.activo' => ['boolean'],
        ];
    }

    private function atributos(): array
    {
        return [
            'form.codigo' => 'código', 'form.nombre' => 'nombre', 'form.ambito' => 'ámbito',
            'form.tipo_carga' => 'tipo de carga', 'form.horas_compromiso' => 'horas comprometidas',
            'form.factor_volumetrico' => 'factor volumétrico', 'form.max_dias_reprogramar' => 'máximo de días para reprogramar',
        ];
    }

    /** Mismos defaults que la tabla `servicio` (migración de fase 3). */
    private static function valoresPorDefecto(): array
    {
        return [
            'codigo' => '', 'nombre' => '', 'ambito' => 'NACIONAL', 'tipo_carga' => '', 'horas_compromiso' => '',
            'factor_volumetrico' => 5000, 'admite_seguro' => true, 'exige_foto_recojo' => false,
            'exige_doc_entrega' => false, 'permite_ventana_entrega' => true, 'permite_cambio_fecha' => true,
            'permite_cambio_lugar' => true, 'cambio_lugar_requiere_aprobacion' => false, 'permite_autorizado' => true,
            'max_dias_reprogramar' => 5, 'visible_cliente' => true, 'activo' => true,
        ];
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
