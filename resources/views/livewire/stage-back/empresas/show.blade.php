<div>
    <div class="mb-6 flex items-start justify-between">
        <div>
            <h1 class="text-xl font-semibold text-gray-900">{{ $tenant->name ?? $tenant->id }}</h1>
            <p class="mt-1 text-gray-500">
                {{ $tenant->siglaOperativa() }} · {{ $tenant->plan?->name ?? 'sin plan' }} ·
                <span @class([
                    'rounded px-2 py-0.5 text-xs font-medium',
                    'bg-green-100 text-green-800' => $tenant->status === 'active',
                    'bg-amber-100 text-amber-800' => $tenant->status === 'trial',
                    'bg-red-100 text-red-800' => $tenant->status === 'suspended',
                ])>{{ $tenant->status }}</span>
            </p>
        </div>
        <div class="flex gap-2">
            @if (! $editando)
                <button wire:click="editar" class="rounded border border-gray-300 px-3 py-1.5 text-sm hover:bg-gray-50">Editar</button>
            @endif
            @if ($tenant->status === 'suspended')
                <button wire:click="reactivar" wire:confirm="¿Reactivar esta empresa?"
                    class="rounded bg-green-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-green-700">Reactivar</button>
            @else
                <button wire:click="suspender" wire:confirm="¿Suspender esta empresa? Se bloquea de inmediato, incluido el login."
                    class="rounded bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700">Suspender</button>
            @endif
        </div>
    </div>

    @if ($error)
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    @if ($editando)
        <form wire:submit="guardar" class="mb-6 space-y-4 rounded-lg bg-white p-6 shadow">
            <div>
                <label for="name" class="block text-sm font-medium text-gray-700">Nombre</label>
                <input wire:model="name" type="text" id="name"
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                @error('name') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
            </div>
            <div>
                <label for="planId" class="block text-sm font-medium text-gray-700">Plan</label>
                <select wire:model="planId" id="planId"
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                    <option value="">Sin plan</option>
                    @foreach ($planes as $plan)
                        <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                    @endforeach
                </select>
                @error('planId') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
            </div>
            <div>
                <label for="customDomain" class="block text-sm font-medium text-gray-700">Dominio propio</label>
                <input wire:model="customDomain" type="text" id="customDomain" placeholder="www.empresa.com"
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                @error('customDomain') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Guardar</button>
                <button type="button" wire:click="$set('editando', false)" class="rounded border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">Cancelar</button>
            </div>
        </form>
    @else
        <div class="mb-6 grid grid-cols-2 gap-4 rounded-lg bg-white p-6 shadow sm:grid-cols-4">
            <div>
                <div class="text-xs uppercase text-gray-500">Dominio</div>
                <div class="mt-1 text-sm text-gray-900">{{ $tenant->custom_domain ?? $tenant->slug.'.courier-saas.test' }}</div>
            </div>
            <div>
                <div class="text-xs uppercase text-gray-500">Alta</div>
                <div class="mt-1 text-sm text-gray-900">{{ $tenant->created_at->format('d/m/Y') }}</div>
            </div>
        </div>
    @endif

    <div class="rounded-lg bg-white p-6 shadow">
        <h2 class="mb-4 text-sm font-semibold uppercase text-gray-500">Historial</h2>
        @forelse ($historial as $actividad)
            <div wire:key="activity-{{ $actividad->id }}" class="border-b border-gray-100 py-2 text-sm last:border-0">
                <span class="text-gray-500">{{ $actividad->created_at->format('d/m/Y H:i') }}</span>
                — <span class="font-medium">{{ $actividad->event }}</span>
                @if ($actividad->attribute_changes)
                    @foreach ($actividad->attribute_changes['attributes'] ?? [] as $campo => $nuevo)
                        <span class="ml-1 text-gray-600">
                            {{ $campo }}: "{{ $actividad->attribute_changes['old'][$campo] ?? '—' }}" → "{{ $nuevo }}"
                        </span>
                    @endforeach
                @endif
            </div>
        @empty
            <p class="text-sm text-gray-500">Sin cambios registrados todavía.</p>
        @endforelse
    </div>
</div>
