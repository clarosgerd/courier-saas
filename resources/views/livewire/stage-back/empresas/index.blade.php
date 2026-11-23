<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="text-xl font-semibold text-gray-900">Empresas</h1>
        <a href="{{ route('stageback.empresas.crear') }}"
            class="rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">
            Nueva empresa
        </a>
    </div>

    <div class="mb-4 flex gap-3">
        <input wire:model.live.debounce.300ms="busqueda" type="text" placeholder="Buscar empresa por nombre"
            class="w-64 rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
        <select wire:model.live="estado" class="rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
            <option value="">Todos los estados</option>
            <option value="trial">Trial</option>
            <option value="active">Activa</option>
            <option value="suspended">Suspendida</option>
        </select>
    </div>

    <div class="overflow-x-auto rounded-lg bg-white shadow">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Empresa</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Sigla</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Plan</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Estado</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Alta</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($empresas as $empresa)
                    <tr wire:key="empresa-{{ $empresa->id }}">
                        <td class="px-4 py-2">
                            <div class="font-medium text-gray-900">{{ $empresa->name }}</div>
                            <div class="text-gray-500">{{ $empresa->custom_domain ?? $empresa->slug.'.'.parse_url(config('app.url'), PHP_URL_HOST) }}</div>
                        </td>
                        <td class="px-4 py-2 font-mono text-gray-700">{{ $empresa->siglaOperativa() }}</td>
                        <td class="px-4 py-2 text-gray-700">{{ $empresa->plan?->name ?? '—' }}</td>
                        <td class="px-4 py-2">
                            <span @class([
                                'rounded px-2 py-0.5 text-xs font-medium',
                                'bg-green-100 text-green-800' => $empresa->status === 'active',
                                'bg-amber-100 text-amber-800' => $empresa->status === 'trial',
                                'bg-red-100 text-red-800' => $empresa->status === 'suspended',
                            ])>
                                {{ $empresa->status }}
                            </span>
                        </td>
                        <td class="px-4 py-2 text-gray-500">{{ $empresa->created_at->format('d/m/Y') }}</td>
                        <td class="px-4 py-2 text-right">
                            <a href="{{ route('stageback.empresas.show', $empresa) }}" class="text-gray-600 hover:underline">Ver</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-6 text-center text-gray-500">No hay empresas que coincidan.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
