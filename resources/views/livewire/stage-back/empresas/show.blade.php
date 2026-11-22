<div>
    <h1 class="text-xl font-semibold text-gray-900">{{ $tenant->name }}</h1>
    <p class="mt-1 text-gray-500">{{ $tenant->siglaOperativa() }} · {{ $tenant->plan?->name ?? 'sin plan' }} · {{ $tenant->status }}</p>
    <p class="mt-6 rounded bg-amber-50 px-4 py-3 text-sm text-amber-800">
        Ficha completa (editar, suspender/reactivar, historial) pendiente -- paso 4 del plan.
    </p>
</div>
