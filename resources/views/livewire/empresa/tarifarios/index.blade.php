<div>
    <div class="mb-6 flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-ink">Tarifarios</h1>
            <p class="mt-1 text-sm text-muted">Precios por servicio. El cotizador usa el tarifario vigente y activo de cada servicio.</p>
        </div>
        <button wire:click="nuevo" class="inline-flex items-center gap-1.5 rounded-lg bg-web-blue px-4 py-2.5 text-sm font-bold text-white hover:opacity-90">
            <span class="material-symbols-rounded icon text-[18px]">add</span> Nuevo tarifario
        </button>
    </div>

    <div class="overflow-x-auto rounded-xl border border-line bg-white">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-[#f7fafc] text-left text-xs font-semibold uppercase text-muted">
                <tr>
                    <th class="px-4 py-3">Nombre</th>
                    <th class="px-4 py-3">Servicio</th>
                    <th class="px-4 py-3">Tipo de cliente</th>
                    <th class="px-4 py-3">Método</th>
                    <th class="px-4 py-3">Vigencia</th>
                    <th class="px-4 py-3">Precios</th>
                    <th class="px-4 py-3">Estado</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($tarifarios as $t)
                    @php($filas = $t->metodo === 'MATRIZ' ? $t->rangos_count : $t->distancias_count)
                    <tr wire:key="tarifario-{{ $t->id }}">
                        <td class="px-4 py-3 font-medium text-ink">{{ $t->nombre }}</td>
                        <td class="px-4 py-3">{{ $t->servicio?->nombre }}</td>
                        <td class="px-4 py-3">{{ $t->tipoCliente?->descripcion ?? 'General' }}</td>
                        <td class="px-4 py-3">{{ $t->metodo === 'MATRIZ' ? 'Matriz' : 'Distancia' }}</td>
                        <td class="px-4 py-3">{{ $t->vigente_desde->format('d/m/Y') }} → {{ $t->vigente_hasta?->format('d/m/Y') ?? 'sin fin' }}</td>
                        <td class="px-4 py-3">
                            @if ($filas)
                                {{ $filas }} {{ $t->metodo === 'MATRIZ' ? 'rangos' : 'tramos' }}
                            @else
                                <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">vacío</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if (in_array($t->id, $vigentes))
                                <span class="rounded bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">vigente</span>
                            @elseif (! $t->activo)
                                <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">inactivo</span>
                            @else
                                <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">fuera de vigencia</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('empresa.tarifarios.editor', $t) }}" class="font-semibold text-web-blue hover:underline">Editar precios</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-10 text-center text-muted">
                            @if ($servicios->isEmpty())
                                Primero creá un <a href="{{ route('empresa.servicios') }}" class="font-semibold text-web-blue hover:underline">servicio</a>.
                            @else
                                Todavía no hay tarifarios.
                                <button wire:click="nuevo" class="font-semibold text-web-blue hover:underline">Crear el primero</button>
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($creando)
        <div class="fixed inset-0 z-40 bg-black/20" wire:click="cerrar"></div>
        <aside class="fixed inset-y-0 right-0 z-50 flex w-full max-w-[480px] flex-col bg-white shadow-xl">
            <div class="flex items-center justify-between border-b border-line px-6 py-4">
                <h2 class="text-lg font-bold text-ink">Nuevo tarifario</h2>
                <button wire:click="cerrar" class="text-muted hover:text-ink" aria-label="Cerrar">
                    <span class="material-symbols-rounded icon">close</span>
                </button>
            </div>
            <form wire:submit="guardar" class="flex min-h-0 flex-1 flex-col">
                <div class="flex-1 overflow-y-auto px-6 py-5">
                    @include('livewire.empresa.tarifarios.partials.cabecera-form', ['metodoBloqueado' => false])
                </div>
                <div class="flex justify-end gap-2 border-t border-line px-6 py-4">
                    <button type="button" wire:click="cerrar" class="rounded-lg px-4 py-2 text-sm font-semibold text-muted hover:bg-[#f2f7fa]">Cancelar</button>
                    <button type="submit" class="rounded-lg bg-web-blue px-5 py-2 text-sm font-bold text-white hover:opacity-90">Crear y cargar precios</button>
                </div>
            </form>
        </aside>
    @endif
</div>
