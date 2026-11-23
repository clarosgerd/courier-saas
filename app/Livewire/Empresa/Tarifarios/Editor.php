<?php

namespace App\Livewire\Empresa\Tarifarios;

use App\Models\Ciudad;
use App\Models\Servicio;
use App\Models\TarifaDistancia;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\TipoCliente;
use App\Support\Tarifas\TarifaResolver;
use App\Support\Tarifas\TramosValidator;
use Illuminate\Support\Facades\DB;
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

    public function guardarCelda(): void
    {
        $filas = $this->validarFilas([
            'filas.*.base' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.adicional' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ], 'kg');

        DB::transaction(function () use ($filas) {
            $this->rangosDeCelda($this->origenId, $this->destinoId)->each->delete();
            foreach ($filas as $f) {
                TarifaRango::create([
                    'tarifario_id' => $this->tarifario->id, 'ciudad_origen_id' => $this->origenId, 'ciudad_destino_id' => $this->destinoId,
                    'peso_desde' => $f['desde'], 'peso_hasta' => $f['hasta'] === '' ? null : $f['hasta'],
                    'importe_base' => $f['base'], 'importe_kg_adicional' => $f['adicional'],
                ]);
            }
        });

        $ruta = $this->nombreRuta($this->origenId, $this->destinoId);
        $this->registrarCambio("Precios de {$ruta}: ".count($filas).' rango(s)');
        $this->mensaje = "Guardado: {$ruta}.";
    }

    public function vaciarCelda(): void
    {
        $this->rangosDeCelda($this->origenId, $this->destinoId)->each->delete();
        $ruta = $this->nombreRuta($this->origenId, $this->destinoId);
        $this->registrarCambio("Precios de {$ruta} eliminados");
        $this->mensaje = "Se quitaron los precios de {$ruta}.";
        $this->filas = [];
        $this->agregarFila();
    }

    /**
     * Copia los rangos GUARDADOS de la celda actual (no lo que esté sin guardar en pantalla) a:
     * `inversa` (destino → origen), `fila` (mismo origen, todos los destinos), `vacias` (toda
     * celda sin precios) o `todas`. Pisa lo que tuvieran las celdas de destino.
     */
    public function copiarA(string $alcance): void
    {
        $origen = $this->rangosDeCelda($this->origenId, $this->destinoId);
        if ($origen->isEmpty()) {
            $this->mensaje = 'Guardá primero los precios de esta ruta para poder copiarlos.';

            return;
        }

        $ciudades = Ciudad::where('activo', true)->pluck('id');
        $conPrecio = TarifaRango::where('tarifario_id', $this->tarifario->id)
            ->get(['ciudad_origen_id', 'ciudad_destino_id'])->map(fn ($r) => $r->ciudad_origen_id.'-'.$r->ciudad_destino_id)->unique();

        $destinos = match ($alcance) {
            'inversa' => collect([[$this->destinoId, $this->origenId]]),
            'fila' => $ciudades->map(fn ($d) => [$this->origenId, $d]),
            'vacias', 'todas' => $ciudades->crossJoin($ciudades),
            default => collect(),
        };
        $destinos = $destinos
            ->reject(fn ($par) => $par[0] === $this->origenId && $par[1] === $this->destinoId)
            ->reject(fn ($par) => $alcance === 'vacias' && $conPrecio->contains($par[0].'-'.$par[1]))
            ->values();

        DB::transaction(function () use ($destinos, $origen) {
            foreach ($destinos as [$o, $d]) {
                $this->rangosDeCelda($o, $d)->each->delete();
                foreach ($origen as $r) {
                    TarifaRango::create(['ciudad_origen_id' => $o, 'ciudad_destino_id' => $d]
                        + $r->only(['tarifario_id', 'peso_desde', 'peso_hasta', 'importe_base', 'importe_kg_adicional']));
                }
            }
        });

        $ruta = $this->nombreRuta($this->origenId, $this->destinoId);
        $this->registrarCambio("Precios de {$ruta} copiados a {$destinos->count()} ruta(s)");
        $this->mensaje = "Se copiaron los precios de {$ruta} a {$destinos->count()} ruta(s).";
    }

    // ---- DISTANCIA -------------------------------------------------------------------------

    public function guardarTramos(): void
    {
        $filas = $this->validarFilas([
            'filas.*.base' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.por_km' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.por_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.peso_minimo' => ['required', 'numeric', 'min:0', 'max:99999'],
        ], 'km');

        DB::transaction(function () use ($filas) {
            $this->tarifario->distancias()->delete();
            foreach ($filas as $f) {
                TarifaDistancia::create([
                    'tarifario_id' => $this->tarifario->id, 'km_desde' => $f['desde'], 'km_hasta' => $f['hasta'] === '' ? null : $f['hasta'],
                    'importe_base' => $f['base'], 'importe_km' => $f['por_km'], 'importe_kg' => $f['por_kg'], 'peso_minimo' => $f['peso_minimo'],
                ]);
            }
        });

        $this->registrarCambio('Tramos de distancia: '.count($filas).' tramo(s)');
        $this->mensaje = 'Tramos guardados.';
        $this->cargarTramos();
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

    /** Reglas por campo + `TramosValidator`; los errores de superposición van a `filas`. */
    private function validarFilas(array $reglasExtra, string $unidad): array
    {
        $this->mensaje = null;
        $filas = $this->validate([
            'filas' => ['required', 'array', 'min:1'],
            'filas.*.desde' => ['required', 'numeric', 'min:0', 'max:99999'],
            'filas.*.hasta' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ] + $reglasExtra, [
            'filas.required' => 'Agregá al menos un tramo.',
        ], [
            'filas.*.desde' => 'desde', 'filas.*.hasta' => 'hasta', 'filas.*.base' => 'importe base',
            'filas.*.adicional' => 'por kg adicional', 'filas.*.por_km' => 'por km', 'filas.*.por_kg' => 'por kg',
            'filas.*.peso_minimo' => 'peso mínimo',
        ])['filas'];

        $errores = TramosValidator::errores($filas, $unidad);
        if ($errores !== []) {
            throw ValidationException::withMessages(['filas' => $errores]);
        }

        return collect($filas)->sortBy(fn ($f) => (float) $f['desde'])->values()->all();
    }

    private function rangosDeCelda(?int $origenId, ?int $destinoId)
    {
        return TarifaRango::where('tarifario_id', $this->tarifario->id)
            ->where('ciudad_origen_id', $origenId)->where('ciudad_destino_id', $destinoId)
            ->orderBy('peso_desde')->get();
    }

    private function nombreRuta(?int $origenId, ?int $destinoId): string
    {
        $nombres = Ciudad::whereIn('id', [$origenId, $destinoId])->pluck('nombre', 'id');

        return ($nombres[$origenId] ?? '?').' → '.($nombres[$destinoId] ?? '?');
    }

    private function registrarCambio(string $descripcion): void
    {
        activity()->performedOn($this->tarifario)->causedBy(auth('web')->user())->event('precios')->log($descripcion);
    }

    private function esMatriz(): bool
    {
        return $this->tarifario->metodo === 'MATRIZ';
    }

    private function tienePrecios(): bool
    {
        return $this->tarifario->rangos()->exists() || $this->tarifario->distancias()->exists();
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
