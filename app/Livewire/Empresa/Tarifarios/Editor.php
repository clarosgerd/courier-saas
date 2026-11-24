<?php

namespace App\Livewire\Empresa\Tarifarios;

use App\Actions\Tarifas\PreciosTarifarioAction;
use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaDistancia;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\TipoCliente;
use App\Support\Tarifas\TarifaResolver;
use App\Support\Tarifas\TramosValidator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * StageADMIN · ADM-08, editor de un tarifario:
 * - MATRIZ: grilla origen × destino con las ciudades activas; clic en una celda → sus rangos de
 *   peso (desde, hasta, base, por kg adicional) editables, y "copiar a" otras celdas.
 * - DISTANCIA: tabla de tramos de km (desde, hasta, base, por km, por kg, peso mínimo).
 * - Simulador: usa `TarifaResolver::fleteMatriz()/fleteDistancia()` -- el MISMO cálculo que el
 *   cotizador, sobre ESTE tarifario aunque todavía no esté vigente. Sin recargos (dependen de
 *   cada envío).
 */
#[Layout('components.layouts.empresa', ['title' => 'Editar tarifario'])]
class Editor extends Component
{
    public Tarifario $tarifario;

    public bool $editandoCabecera = false;

    public array $form = [];

    public ?int $origenId = null;

    public ?int $destinoId = null;

    /** Filas de la celda (MATRIZ) o tramos (DISTANCIA) en edición. */
    public array $filas = [];

    public ?string $mensaje = null;

    public ?int $simOrigenId = null;

    public ?int $simDestinoId = null;

    public string $simKm = '';

    public string $simPeso = '1';

    public ?array $simResultado = null;

    public function mount(Tarifario $tarifario): void
    {
        $this->tarifario = $tarifario;
        if ($this->esMatriz()) {
            $primera = Ciudad::where('activo', true)->orderBy('id')->value('id');
            $this->simOrigenId = $this->simDestinoId = $primera;
        } else {
            $this->cargarTramos();
        }
    }

    // ---- Cabecera --------------------------------------------------------------------------

    public function editarCabecera(): void
    {
        $this->resetValidation();
        $this->form = array_merge(TarifarioForm::valoresPorDefecto(), [
            'nombre' => $this->tarifario->nombre,
            'servicio_id' => $this->tarifario->servicio_id,
            'tipo_cliente_id' => $this->tarifario->tipo_cliente_id ?? '',
            'metodo' => $this->tarifario->metodo,
            'vigente_desde' => $this->tarifario->vigente_desde->toDateString(),
            'vigente_hasta' => $this->tarifario->vigente_hasta?->toDateString() ?? '',
            'activo' => $this->tarifario->activo,
        ]);
        $this->editandoCabecera = true;
    }

    public function guardarCabecera(): void
    {
        $this->tarifario->update(TarifarioForm::validar($this, $this->form, $this->tienePrecios()));
        $this->editandoCabecera = false;
    }

    // ---- MATRIZ ----------------------------------------------------------------------------

    public function seleccionarCelda(int $origenId, int $destinoId): void
    {
        $this->resetValidation();
        $this->mensaje = null;
        $this->origenId = $origenId;
        $this->destinoId = $destinoId;
        $this->filas = $this->rangosDeCelda($origenId, $destinoId)
            ->map(fn (TarifaRango $r) => [
                'desde' => (float) $r->peso_desde, 'hasta' => $r->peso_hasta === null ? '' : (float) $r->peso_hasta,
                'base' => (float) $r->importe_base, 'adicional' => (float) $r->importe_kg_adicional,
            ])->all();
        if ($this->filas === []) {
            $this->agregarFila();
        }
        $this->simOrigenId = $origenId;
        $this->simDestinoId = $destinoId;
    }

    public function cerrarCelda(): void
    {
        $this->origenId = $this->destinoId = null;
        $this->filas = [];
    }

    public function agregarFila(): void
    {
        $ultima = end($this->filas) ?: null;
        $desde = $ultima ? ($ultima['hasta'] === '' ? '' : $ultima['hasta']) : 0;
        $this->filas[] = $this->esMatriz()
            ? ['desde' => $desde, 'hasta' => '', 'base' => '', 'adicional' => 0]
            : ['desde' => $desde, 'hasta' => '', 'base' => '', 'por_km' => 0, 'por_kg' => 0, 'peso_minimo' => 1];
    }

    public function quitarFila(int $indice): void
    {
        unset($this->filas[$indice]);
        $this->filas = array_values($this->filas);
    }

    // La carga de precios vive en `PreciosTarifarioAction` -- la misma que usa la API de StageADMIN.

    // La validación la hace la Action (no `$this->validate()`), así que los errores del intento
    // anterior hay que limpiarlos a mano antes de cada guardado.
    public function guardarCelda(): void
    {
        $this->resetValidation();
        $this->mensaje = null;
        $this->precios()->guardarRuta($this->tarifario, $this->origenId, $this->destinoId, $this->filas, auth('web')->user());
        $this->mensaje = 'Guardado: '.$this->precios()->nombreRuta($this->origenId, $this->destinoId).'.';
    }

    public function vaciarCelda(): void
    {
        $this->precios()->vaciarRuta($this->tarifario, $this->origenId, $this->destinoId, auth('web')->user());
        $this->mensaje = 'Se quitaron los precios de '.$this->precios()->nombreRuta($this->origenId, $this->destinoId).'.';
        $this->filas = [];
        $this->agregarFila();
    }

    /** Copia los rangos GUARDADOS de la celda actual (no lo que esté sin guardar en pantalla). */
    public function copiarA(string $alcance): void
    {
        try {
            $copiadas = $this->precios()->copiarRuta($this->tarifario, $this->origenId, $this->destinoId, $alcance, auth('web')->user());
        } catch (ValidationException) {
            $this->mensaje = 'Guardá primero los precios de esta ruta para poder copiarlos.';

            return;
        }

        $this->mensaje = 'Se copiaron los precios de '.$this->precios()->nombreRuta($this->origenId, $this->destinoId)." a {$copiadas} ruta(s).";
    }

    // ---- DISTANCIA -------------------------------------------------------------------------

    public function guardarTramos(): void
    {
        $this->resetValidation();
        $this->mensaje = null;
        $this->precios()->guardarTramos($this->tarifario, $this->filas, auth('web')->user());
        $this->mensaje = 'Tramos guardados.';
        $this->cargarTramos();
    }

    private function precios(): PreciosTarifarioAction
    {
        return app(PreciosTarifarioAction::class);
    }

    private function cargarTramos(): void
    {
        $this->filas = $this->tarifario->distancias()->orderBy('km_desde')->get()
            ->map(fn (TarifaDistancia $t) => [
                'desde' => (float) $t->km_desde, 'hasta' => $t->km_hasta === null ? '' : (float) $t->km_hasta,
                'base' => (float) $t->importe_base, 'por_km' => (float) $t->importe_km,
                'por_kg' => (float) $t->importe_kg, 'peso_minimo' => (float) $t->peso_minimo,
            ])->all();
        if ($this->filas === []) {
            $this->agregarFila();
        }
    }

    // ---- Simulador -------------------------------------------------------------------------

    public function simular(): void
    {
        $this->simResultado = null;
        $reglas = ['simPeso' => ['required', 'numeric', 'gt:0', 'max:99999']];
        $reglas += $this->esMatriz()
            ? ['simOrigenId' => ['required', 'integer'], 'simDestinoId' => ['required', 'integer']]
            : ['simKm' => ['required', 'numeric', 'min:0', 'max:99999']];
        $this->validate($reglas, [], ['simPeso' => 'peso', 'simKm' => 'distancia', 'simOrigenId' => 'origen', 'simDestinoId' => 'destino']);

        $resolver = new TarifaResolver;
        $precio = $this->esMatriz()
            ? $resolver->fleteMatriz($this->tarifario, $this->simOrigenId, $this->simDestinoId, (float) $this->simPeso)
            : $resolver->fleteDistancia($this->tarifario, (float) $this->simKm, (float) $this->simPeso);

        $this->simResultado = [
            'precio' => $precio,
            'detalle' => $this->esMatriz()
                ? $this->nombreRuta($this->simOrigenId, $this->simDestinoId).", {$this->simPeso} kg"
                : "{$this->simKm} km, {$this->simPeso} kg",
        ];
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    private function rangosDeCelda(int $origenId, int $destinoId)
    {
        return $this->precios()->rangos($this->tarifario, $origenId, $destinoId);
    }

    private function nombreRuta(int $origenId, int $destinoId): string
    {
        return $this->precios()->nombreRuta($origenId, $destinoId);
    }

    private function esMatriz(): bool
    {
        return $this->tarifario->metodo === 'MATRIZ';
    }

    private function tienePrecios(): bool
    {
        return $this->precios()->tienePrecios($this->tarifario);
    }

    public function render()
    {
        $ciudades = Ciudad::where('activo', true)->orderBy('id')->get(['id', 'codigo', 'nombre']);
        $celdas = $this->esMatriz()
            ? TarifaRango::where('tarifario_id', $this->tarifario->id)
                ->selectRaw('ciudad_origen_id, ciudad_destino_id, count(*) as rangos, min(importe_base) as desde')
                ->groupBy('ciudad_origen_id', 'ciudad_destino_id')->get()
                ->keyBy(fn ($c) => $c->ciudad_origen_id.'-'.$c->ciudad_destino_id)
            : collect();

        $filasValidas = collect($this->filas)->filter(fn ($f) => is_numeric($f['desde'] ?? null)
            && (($f['hasta'] ?? '') === '' || is_numeric($f['hasta'])))->values()->all();

        return view('livewire.empresa.tarifarios.editor', [
            'ciudades' => $ciudades,
            'celdas' => $celdas,
            'huecos' => ($this->origenId || ! $this->esMatriz()) ? TramosValidator::huecos($filasValidas, $this->esMatriz() ? 'kg' : 'km') : [],
            'vigente' => Tarifario::vigente()->whereKey($this->tarifario->id)->exists(),
            'servicios' => Servicio::orderBy('nombre')->get(),
            'tiposCliente' => TipoCliente::orderBy('descripcion')->get(),
        ]);
    }
}
