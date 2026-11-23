<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="text-xl font-semibold text-gray-900">Monitoreo</h1>
        <button wire:click="refrescar" class="rounded border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50">Refrescar</button>
    </div>

    <div class="overflow-x-auto rounded-lg bg-white shadow">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Empresa</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Plan</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Guías del mes</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Excedente</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">BD</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Fallos (24h / total)</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500">Último error</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($filas as $fila)
                    <tr wire:key="monitoreo-{{ $fila['tenant']->id }}">
                        <td class="px-3 py-2">
                            <a href="{{ route('stageback.empresas.show', $fila['tenant']) }}" class="font-medium text-gray-900 hover:underline">
                                {{ $fila['tenant']->name ?? $fila['tenant']->id }}
                            </a>
                        </td>
                        <td class="px-3 py-2 text-gray-700">{{ $fila['tenant']->plan?->name ?? '—' }}</td>
                        <td class="px-3 py-2 text-gray-700">{{ $fila['uso']['guias_creadas'] }}</td>
                        <td class="px-3 py-2">
                            @if ($fila['uso']['excedente'] === null)
                                <span class="text-gray-400">sin plan</span>
                            @elseif ($fila['uso']['excedente'] > 0)
                                <span class="font-medium text-amber-700">{{ $fila['uso']['excedente'] }} (~{{ $fila['uso']['cargo_excedente_estimado'] }})</span>
                            @else
                                <span class="text-gray-500">0</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            @if ($fila['salud']['bd_alcanzable'])
                                <span class="rounded bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">OK</span>
                            @else
                                <span class="rounded bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">sin conexión</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            <span @class(['font-medium text-red-700' => $fila['salud']['jobs_fallidos_24h'] > 0])>
                                {{ $fila['salud']['jobs_fallidos_24h'] }}
                            </span>
                            / {{ $fila['salud']['jobs_fallidos_total'] }}
                        </td>
                        <td class="px-3 py-2 text-gray-500">
                            {{ $fila['salud']['ultimo_error']['mensaje'] ?? '—' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="px-3 py-6 text-center text-gray-500">No hay empresas todavía.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
