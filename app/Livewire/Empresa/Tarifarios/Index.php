<?php

namespace App\Livewire\Empresa\Tarifarios;

use App\Models\Servicio;
use App\Models\Tarifario;
use App\Models\TipoCliente;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * StageADMIN · ADM-08 Tarifarios -- lista + alta. Los precios se cargan en el editor
 * (`Tarifarios\Editor`), al que se entra apenas se crea el tarifario.
 */
#[Layout('components.layouts.empresa', ['title' => 'Tarifarios'])]
class Index extends Component
{
    public bool $creando = false;

    public array $form = [];

    public function nuevo(): void
    {
        $this->resetValidation();
        $this->form = TarifarioForm::valoresPorDefecto();
        $this->creando = true;
    }

    public function cerrar(): void
    {
        $this->creando = false;
    }

    public function guardar(): void
    {
        $datos = TarifarioForm::validar($this, $this->form);
        $tarifario = Tarifario::create($datos + ['created_by' => auth('web')->id()]);

        $this->redirectRoute('empresa.tarifarios.editor', $tarifario);
    }

    public function render()
    {
        $tarifarios = Tarifario::with(['servicio', 'tipoCliente'])->withCount(['rangos', 'distancias'])
            ->orderByDesc('activo')->orderBy('nombre')->get();
        $vigentes = Tarifario::vigente()->pluck('id')->all();

        return view('livewire.empresa.tarifarios.index', [
            'tarifarios' => $tarifarios,
            'vigentes' => $vigentes,
            'servicios' => Servicio::orderBy('nombre')->get(),
            'tiposCliente' => TipoCliente::orderBy('descripcion')->get(),
        ]);
    }
}
