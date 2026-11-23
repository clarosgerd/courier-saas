<div>
    <h1 class="mb-6 text-xl font-semibold text-gray-900">Catálogos</h1>

    <div class="mb-4 flex flex-wrap gap-2">
        @foreach ($tipos as $tipo)
            <button wire:click="cambiarTipo('{{ $tipo }}')"
                @class(['rounded px-3 py-1 text-sm', 'bg-primary text-white' => $tipoActivo === $tipo, 'bg-gray-200 text-gray-600' => $tipoActivo !== $tipo])>
                {{ $tipo }}
            </button>
        @endforeach
    </div>

    @if ($mensaje)
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ $mensaje }}</p>
    @endif
    @if ($error)
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    <div class="mb-4">
        <button wire:click="sincronizar" wire:confirm="¿Empujar el maestro de '{{ $tipoActivo }}' a todas las empresas?"
            class="rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">
            Sincronizar a todas las empresas
        </button>
    </div>

    <div class="overflow-x-auto rounded-lg bg-white shadow">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    @foreach ($config['columnas'] as $columna)
                        <th class="px-3 py-2 text-left font-medium text-gray-500">{{ $columna }}</th>
                    @endforeach
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach ($filas as $fila)
                    @php $clave = $fila->{$config['pk']}; @endphp
                    <tr wire:key="fila-{{ $tipoActivo }}-{{ $clave }}">
                        @if ($editandoClave === (string) $clave)
                            @foreach ($config['columnas'] as $columna)
                                <td class="px-3 py-1">
                                    <input wire:model="filaEditada.{{ $columna }}" type="text"
                                        class="w-full rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
                                </td>
                            @endforeach
                            <td class="px-3 py-1 text-right whitespace-nowrap">
                                <button wire:click="guardarEdicion" class="text-green-700 hover:underline">Guardar</button>
                                <button wire:click="cancelarEdicion" class="ml-2 text-gray-500 hover:underline">Cancelar</button>
                            </td>
                        @else
                            @foreach ($config['columnas'] as $columna)
                                <td class="px-3 py-2 text-gray-700">{{ $fila->{$columna} }}</td>
                            @endforeach
                            <td class="px-3 py-2 text-right">
                                <button wire:click="editar('{{ $clave }}')" class="text-gray-600 hover:underline">Editar</button>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="mt-6 max-w-2xl rounded-lg bg-white p-6 shadow">
        <h2 class="mb-4 text-sm font-semibold uppercase text-gray-500">Agregar fila</h2>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            @foreach ($config['columnas'] as $columna)
                <div>
                    <label class="block text-xs text-gray-500">{{ $columna }}</label>
                    <input wire:model="nuevaFila.{{ $columna }}" type="text"
                        class="mt-1 block w-full rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
                </div>
            @endforeach
        </div>
        <button wire:click="agregar" class="mt-4 rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">
            Agregar
        </button>
    </div>
</div>
