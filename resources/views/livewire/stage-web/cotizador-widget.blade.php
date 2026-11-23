<div class="mt-6 rounded-xl border border-line bg-white p-5 shadow-sm">
    <form wire:submit="cotizar" class="grid gap-3 sm:grid-cols-3">
        <div>
            <label class="block text-xs font-semibold text-muted">Origen</label>
            <input wire:model="originCity" type="text" placeholder="Santa Cruz"
                class="mt-1 block w-full rounded border-gray-300 text-sm shadow-sm focus:border-web-blue focus:ring-web-blue">
        </div>
        <div>
            <label class="block text-xs font-semibold text-muted">Destino</label>
            <input wire:model="destinationCity" type="text" placeholder="La Paz"
                class="mt-1 block w-full rounded border-gray-300 text-sm shadow-sm focus:border-web-blue focus:ring-web-blue">
        </div>
        <div>
            <label class="block text-xs font-semibold text-muted">Peso (kg)</label>
            <input wire:model="weightKg" type="number" step="0.1" min="0" placeholder="1.5"
                class="mt-1 block w-full rounded border-gray-300 text-sm shadow-sm focus:border-web-blue focus:ring-web-blue">
        </div>
        <div class="sm:col-span-3">
            <label class="block text-xs font-semibold text-muted">Servicio</label>
            <select wire:model="servicioId"
                class="mt-1 block w-full rounded border-gray-300 text-sm shadow-sm focus:border-web-blue focus:ring-web-blue">
                <option value="">Elegí un servicio</option>
                @foreach ($servicios as $servicio)
                    <option value="{{ $servicio->id }}">{{ $servicio->nombre }}</option>
                @endforeach
            </select>
        </div>
        <div class="sm:col-span-3">
            <button type="submit" class="w-full rounded-lg bg-web-blue px-6 py-3 text-sm font-bold text-white hover:opacity-90">
                Cotizar envío
            </button>
        </div>
    </form>

    @if ($error)
        <p class="mt-4 rounded bg-red-50 px-3 py-2 text-sm text-brand-red">{{ $error }}</p>
    @endif

    @if ($resultado)
        <div class="mt-4 rounded-lg bg-[#f2f7fa] px-4 py-4 text-center">
            @if ($resultado['tiene_tarifa_configurada'])
                <p class="text-xs text-muted">{{ $resultado['origin_city'] }} → {{ $resultado['destination_city'] }}</p>
                <p class="mt-1 text-2xl font-extrabold text-web-blue">Bs {{ number_format($resultado['price'], 2) }}</p>
            @else
                <p class="text-sm text-muted">Todavía no hay una tarifa configurada para ese trayecto.</p>
            @endif
        </div>
    @endif
</div>
