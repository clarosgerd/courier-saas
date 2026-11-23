@php
    $esMatriz = $tarifario->metodo === 'MATRIZ';
    $num = 'w-full rounded-md border border-line px-2 py-1.5 text-right text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue';
    $bs = fn ($v) => 'Bs '.number_format((float) $v, 2, ',', '.');
@endphp
<div>
    <a href="{{ route('empresa.tarifarios') }}" class="mb-3 inline-flex items-center gap-1 text-sm font-semibold text-muted hover:text-ink">
        <span class="material-symbols-rounded icon text-[18px]">arrow_back</span> Tarifarios
    </a>

    {{-- Cabecera --}}
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-2xl font-bold text-ink">{{ $tarifario->nombre }}</h1>
                @if ($vigente)
                    <span class="rounded bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">vigente</span>
                @elseif (! $tarifario->activo)
                    <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">inactivo</span>
                @else
                    <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">fuera de vigencia</span>
                @endif
            </div>
            <p class="mt-1 text-sm text-muted">
                {{ $tarifario->servicio?->nombre }} · {{ $tarifario->tipoCliente?->descripcion ?? 'General' }} ·
                {{ $esMatriz ? 'Matriz' : 'Distancia' }} · {{ $tarifario->moneda }} ·
                {{ $tarifario->vigente_desde->format('d/m/Y') }} → {{ $tarifario->vigente_hasta?->format('d/m/Y') ?? 'sin fin' }}
            </p>
            <x-empresa.ultimo-cambio :modelo="$tarifario" class="mt-1" />
        </div>
        <button wire:click="editarCabecera" class="rounded-lg border border-line bg-white px-4 py-2 text-sm font-semibold text-ink hover:bg-[#f7fafc]">Editar datos</button>
    </div>

    @if ($mensaje)
        <p class="mb-4 rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800">{{ $mensaje }}</p>
    @endif

    <div class="grid gap-6 xl:grid-cols-[1fr_300px]">
        <div class="min-w-0 space-y-6">
            @if ($esMatriz)
                {{-- Grilla origen × destino --}}
                <div class="rounded-xl border border-line bg-white p-4">
                    <p class="mb-3 text-sm text-muted">Filas: <b class="text-ink">origen</b>. Columnas: <b class="text-ink">destino</b>. Hacé clic en una ruta para cargar sus precios.</p>
                    <div class="overflow-x-auto">
                        <table class="w-full border-separate border-spacing-1 text-xs">
                            <thead>
                                <tr>
                                    <th></th>
                                    @foreach ($ciudades as $d)
                                        <th class="px-1 py-1 font-semibold text-muted" title="{{ $d->nombre }}">{{ $d->codigo }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($ciudades as $o)
                                    <tr>
                                        <th class="whitespace-nowrap pr-2 text-left font-semibold text-muted" title="{{ $o->nombre }}">{{ $o->codigo }}</th>
                                        @foreach ($ciudades as $d)
                                            @php($celda = $celdas[$o->id.'-'.$d->id] ?? null)
                                            <td>
                                                <button wire:click="seleccionarCelda({{ $o->id }}, {{ $d->id }})"
                                                    title="{{ $o->nombre }} → {{ $d->nombre }}"
                                                    @class([
                                                        'h-12 w-full min-w-[64px] rounded-md border text-center leading-tight',
                                                        'border-web-blue bg-web-blue text-white' => $origenId === $o->id && $destinoId === $d->id,
                                                        'border-[#bcd3e6] bg-[#e8f0f8] text-ink hover:border-web-blue' => $celda && ! ($origenId === $o->id && $destinoId === $d->id),
                                                        'border-dashed border-line text-muted hover:border-web-blue hover:text-web-blue' => ! $celda && ! ($origenId === $o->id && $destinoId === $d->id),
                                                    ])>
                                                    @if ($celda)
                                                        <span class="block font-bold">{{ number_format((float) $celda->desde, 0) }}</span>
                                                        <span class="block text-[10px] opacity-75">{{ $celda->rangos }} rango{{ $celda->rangos > 1 ? 's' : '' }}</span>
                                                    @else
                                                        +
                                                    @endif
                                                </button>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-2 text-xs text-muted">Cada celda muestra el importe base más bajo (Bs) y cuántos rangos de peso tiene.</p>
                </div>
            @endif

            {{-- Editor de rangos (celda) o tramos (distancia) --}}
            @if (! $esMatriz || $origenId)
                <div class="rounded-xl border border-line bg-white p-5">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-base font-bold text-ink">
                            @if ($esMatriz)
                                {{ $ciudades->firstWhere('id', $origenId)?->nombre }} → {{ $ciudades->firstWhere('id', $destinoId)?->nombre }}
                            @else
                                Tramos por distancia
                            @endif
                        </h2>
                        @if ($esMatriz)
                            <button wire:click="cerrarCelda" class="text-sm font-semibold text-muted hover:text-ink">Cerrar</button>
                        @endif
                    </div>

                    <table class="w-full text-sm">
                        <thead class="text-left text-xs font-semibold uppercase text-muted">
                            <tr>
                                <th class="pb-2 pr-2">Desde ({{ $esMatriz ? 'kg' : 'km' }})</th>
                                <th class="pb-2 pr-2">Hasta ({{ $esMatriz ? 'kg' : 'km' }})</th>
                                <th class="pb-2 pr-2">Base (Bs)</th>
                                @if ($esMatriz)
                                    <th class="pb-2 pr-2">Por kg adicional</th>
                                @else
                                    <th class="pb-2 pr-2">Por km</th>
                                    <th class="pb-2 pr-2">Por kg</th>
                                    <th class="pb-2 pr-2">Peso mínimo</th>
                                @endif
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($filas as $i => $fila)
                                <tr wire:key="fila-{{ $i }}">
                                    <td class="py-1 pr-2"><input wire:model.blur="filas.{{ $i }}.desde" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                    <td class="py-1 pr-2"><input wire:model.blur="filas.{{ $i }}.hasta" type="number" step="0.01" min="0" placeholder="sin tope" class="{{ $num }}"></td>
                                    <td class="py-1 pr-2"><input wire:model="filas.{{ $i }}.base" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                    @if ($esMatriz)
                                        <td class="py-1 pr-2"><input wire:model="filas.{{ $i }}.adicional" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                    @else
                                        <td class="py-1 pr-2"><input wire:model="filas.{{ $i }}.por_km" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                        <td class="py-1 pr-2"><input wire:model="filas.{{ $i }}.por_kg" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                        <td class="py-1 pr-2"><input wire:model="filas.{{ $i }}.peso_minimo" type="number" step="0.01" min="0" class="{{ $num }}"></td>
                                    @endif
                                    <td class="py-1 text-right">
                                        <button wire:click="quitarFila({{ $i }})" class="text-muted hover:text-brand-red" title="Quitar">
                                            <span class="material-symbols-rounded icon text-[20px]">delete</span>
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>

                    @if ($errors->any())
                        <ul class="mt-3 space-y-1 rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700">
                            @foreach (collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'filas'))->flatten()->unique() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($huecos)
                        <ul class="mt-3 space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            @foreach ($huecos as $h) <li>{{ $h }}</li> @endforeach
                        </ul>
                    @endif

                    <p class="mt-3 text-xs text-muted">
                        @if ($esMatriz)
                            Precio = base + (peso − desde) × por kg adicional. "Hasta" vacío = sin tope (solo el último rango).
                        @else
                            Precio = base + km × por km + max(peso, peso mínimo) × por kg. "Hasta" vacío = sin tope.
                        @endif
                    </p>

                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <button wire:click="agregarFila" class="rounded-lg border border-line px-3 py-2 text-sm font-semibold text-ink hover:bg-[#f7fafc]">
                            + Agregar {{ $esMatriz ? 'rango' : 'tramo' }}
                        </button>
                        <button wire:click="{{ $esMatriz ? 'guardarCelda' : 'guardarTramos' }}" class="rounded-lg bg-web-blue px-5 py-2 text-sm font-bold text-white hover:opacity-90">
                            Guardar
                        </button>
                        @if ($esMatriz && isset($celdas[$origenId.'-'.$destinoId]))
                            <button wire:click="vaciarCelda" wire:confirm="¿Quitar todos los precios de esta ruta?" class="ml-auto text-sm font-semibold text-brand-red hover:underline">
                                Quitar precios de esta ruta
                            </button>
                        @endif
                    </div>

                    @if ($esMatriz && isset($celdas[$origenId.'-'.$destinoId]))
                        <div class="mt-5 border-t border-line pt-4">
                            <p class="mb-2 text-xs font-extrabold uppercase tracking-widest text-muted">Copiar estos precios (guardados) a</p>
                            <div class="flex flex-wrap gap-2 text-sm">
                                @foreach ([
                                    'inversa' => 'La ruta inversa',
                                    'fila' => 'Todos los destinos desde '.$ciudades->firstWhere('id', $origenId)?->nombre,
                                    'vacias' => 'Todas las rutas sin precio',
                                    'todas' => 'Todas las rutas',
                                ] as $alcance => $etiqueta)
                                    <button wire:click="copiarA('{{ $alcance }}')"
                                        @if ($alcance !== 'vacias') wire:confirm="Se reemplazan los precios que ya tengan esas rutas. ¿Continuar?" @endif
                                        class="rounded-lg border border-line px-3 py-1.5 font-semibold text-ink hover:border-web-blue hover:text-web-blue">
                                        {{ $etiqueta }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        </div>

        {{-- Simulador --}}
        <aside class="h-fit rounded-xl border border-line bg-white p-5 xl:sticky xl:top-8">
            <h2 class="text-base font-bold text-ink">Simulador</h2>
            <p class="mt-0.5 text-xs text-muted">Mismo cálculo que el cotizador, sobre este tarifario. No incluye recargos.</p>
            <form wire:submit="simular" class="mt-4 space-y-3">
                @if ($esMatriz)
                    @foreach (['simOrigenId' => 'Origen', 'simDestinoId' => 'Destino'] as $campo => $etiqueta)
                        <div>
                            <label class="block text-xs font-semibold text-muted">{{ $etiqueta }}</label>
                            <select wire:model="{{ $campo }}" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-sm focus:border-web-blue focus:outline-none">
                                @foreach ($ciudades as $c) <option value="{{ $c->id }}">{{ $c->nombre }}</option> @endforeach
                            </select>
                        </div>
                    @endforeach
                @else
                    <div>
                        <label class="block text-xs font-semibold text-muted">Distancia (km)</label>
                        <input wire:model="simKm" type="number" step="0.1" min="0" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-sm focus:border-web-blue focus:outline-none">
                        @error('simKm') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-semibold text-muted">Peso tarifable (kg)</label>
                    <input wire:model="simPeso" type="number" step="0.1" min="0" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-sm focus:border-web-blue focus:outline-none">
                    @error('simPeso') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="w-full rounded-lg bg-web-blue px-4 py-2 text-sm font-bold text-white hover:opacity-90">Calcular</button>
            </form>
            @if ($simResultado)
                <div class="mt-4 rounded-lg bg-[#f2f7fa] p-4 text-center">
                    @if ($simResultado['precio'] !== null)
                        <div class="text-2xl font-extrabold text-ink">{{ $bs($simResultado['precio']) }}</div>
                    @else
                        <div class="text-sm font-semibold text-amber-800">Sin precio para este caso</div>
                    @endif
                    <div class="mt-1 text-xs text-muted">{{ $simResultado['detalle'] }}</div>
                </div>
            @endif
        </aside>
    </div>

    @if ($editandoCabecera)
        <div class="fixed inset-0 z-40 bg-black/20" wire:click="$set('editandoCabecera', false)"></div>
        <aside class="fixed inset-y-0 right-0 z-50 flex w-full max-w-[480px] flex-col bg-white shadow-xl">
            <div class="flex items-center justify-between border-b border-line px-6 py-4">
                <h2 class="text-lg font-bold text-ink">Datos del tarifario</h2>
                <button wire:click="$set('editandoCabecera', false)" class="text-muted hover:text-ink" aria-label="Cerrar">
                    <span class="material-symbols-rounded icon">close</span>
                </button>
            </div>
            <form wire:submit="guardarCabecera" class="flex min-h-0 flex-1 flex-col">
                <div class="flex-1 overflow-y-auto px-6 py-5">
                    @include('livewire.empresa.tarifarios.partials.cabecera-form', [
                        'metodoBloqueado' => $tarifario->rangos()->exists() || $tarifario->distancias()->exists(),
                    ])
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-6 py-4">
                    <button type="button" wire:click="$set('editandoCabecera', false)" class="rounded-lg px-4 py-2 text-sm font-semibold text-muted hover:bg-[#f2f7fa]">Cancelar</button>
                    <button type="submit" class="rounded-lg bg-web-blue px-5 py-2 text-sm font-bold text-white hover:opacity-90">Guardar</button>
                </div>
            </form>
        </aside>
    @endif
</div>
