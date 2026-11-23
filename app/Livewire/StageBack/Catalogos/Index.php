<?php

namespace App\Livewire\StageBack\Catalogos;

use App\Actions\SincronizarCatalogoCentralAction;
use App\Support\CatalogoCentralRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * BCK-04. CRUD genérico sobre el maestro central de `CatalogoCentralRegistry` -- reusa
 * `CatalogoCentralRegistry::reglasPara()` y `SincronizarCatalogoCentralAction` tal cual, nunca
 * llama a `CatalogoCentralController` por HTTP. Sin DELETE (mismo criterio que el controller de
 * API: la sincronización nunca borra del lado del tenant, así que una baja centralizada sería
 * engañosa).
 */
#[Layout('components.layouts.stageback')]
class Index extends Component
{
    public string $tipoActivo;

    public array $nuevaFila = [];

    public ?string $editandoClave = null;

    public array $filaEditada = [];

    public ?string $mensaje = null;

    public ?string $error = null;

    public function mount(): void
    {
        $this->tipoActivo = array_key_first(CatalogoCentralRegistry::TIPOS);
        $this->resetNuevaFila();
    }

    public function cambiarTipo(string $tipo): void
    {
        $this->tipoActivo = $tipo;
        $this->editandoClave = null;
        $this->mensaje = null;
        $this->error = null;
        $this->resetNuevaFila();
    }

    public function agregar(): void
    {
        $this->error = null;
        $this->mensaje = null;

        try {
            $data = validator($this->limpiarVacios($this->nuevaFila), CatalogoCentralRegistry::reglasPara($this->tipoActivo))->validate();
            DB::table($this->tipoActivo)->insert($data);
            $this->resetNuevaFila();
            $this->mensaje = 'Fila agregada al maestro central.';
        } catch (ValidationException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function editar(string $clave): void
    {
        $config = CatalogoCentralRegistry::TIPOS[$this->tipoActivo];
        $this->editandoClave = $clave;
        $this->filaEditada = (array) DB::table($this->tipoActivo)->where($config['pk'], $clave)->first();
        $this->mensaje = null;
        $this->error = null;
    }

    public function guardarEdicion(): void
    {
        $config = CatalogoCentralRegistry::TIPOS[$this->tipoActivo];
        $this->error = null;

        try {
            $data = validator($this->limpiarVacios($this->filaEditada), CatalogoCentralRegistry::reglasPara($this->tipoActivo, paraActualizar: true))->validate();

            if ($data !== []) {
                DB::table($this->tipoActivo)->where($config['pk'], $this->editandoClave)->update($data);
            }

            $this->editandoClave = null;
            $this->mensaje = 'Fila actualizada.';
        } catch (ValidationException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function cancelarEdicion(): void
    {
        $this->editandoClave = null;
    }

    public function sincronizar(): void
    {
        $resultado = (new SincronizarCatalogoCentralAction)->handle($this->tipoActivo);
        $this->mensaje = "Sincronizado a {$resultado['tenants_actualizados']} empresa(s) ({$resultado['filas']} filas).";
    }

    private function resetNuevaFila(): void
    {
        $this->nuevaFila = array_fill_keys(CatalogoCentralRegistry::TIPOS[$this->tipoActivo]['columnas'], '');
    }

    /**
     * El registro no sabe qué columna es booleana/numérica -- todos los campos se editan como
     * texto plano, y `resetNuevaFila()` arranca con las 8 columnas en `''` aunque el usuario
     * nunca las toque. Un string vacío en una columna no-texto (ej. `restringida` boolean)
     * revienta en Postgres (`invalid input syntax for type boolean: ""`); un `null` explícito
     * también revienta si la columna es NOT NULL con default (`restringida boolean default
     * false`) -- un NULL explícito en el INSERT pisa el default, Postgres no lo deja pasar. Hay
     * que QUITAR la clave entera (no mandar nada), igual que un campo realmente omitido en un
     * request HTTP normal -- ahí sí entra el default de la columna.
     */
    private function limpiarVacios(array $datos): array
    {
        return array_filter($datos, fn ($valor) => $valor !== '');
    }

    public function render()
    {
        $config = CatalogoCentralRegistry::TIPOS[$this->tipoActivo];

        return view('livewire.stage-back.catalogos.index', [
            'tipos' => array_keys(CatalogoCentralRegistry::TIPOS),
            'config' => $config,
            'filas' => DB::table($this->tipoActivo)->orderBy($config['pk'])->get(),
        ]);
    }
}
