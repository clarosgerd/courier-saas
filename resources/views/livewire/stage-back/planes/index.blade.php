<div>
    <div class="mb-6 flex items-center justify-between">
        <div>
            <h1 class="text-xl font-semibold text-gray-900">Planes</h1>
            <p class="mt-1 text-sm text-gray-500">Lo incluido y los precios de referencia. El cobro del SaaS todavía no está activo: el uso solo se mide.</p>
        </div>
        <button wire:click="nuevo" class="rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">Nuevo plan</button>
    </div>

    @if ($error)
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    <div class="overflow-x-auto rounded-lg bg-white shadow">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Plan</th>
                    <th class="px-4 py-2 text-right font-medium text-gray-500">Mensual</th>
                    <th class="px-4 py-2 text-right font-medium text-gray-500">Guías incluidas</th>
                    <th class="px-4 py-2 text-right font-medium text-gray-500">Guía extra</th>
                    <th class="px-4 py-2 text-right font-medium text-gray-500">Empresas</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Público</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Estado</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($planes as $plan)
                    <tr wire:key="plan-{{ $plan->id }}" @class(['text-gray-400' => ! $plan->activo])>
                        <td class="px-4 py-2">
                            <div class="font-medium text-gray-900">{{ $plan->name }}</div>
                            @if ($plan->descripcion) <div class="text-gray-500">{{ $plan->descripcion }}</div> @endif
                        </td>
                        <td class="whitespace-nowrap px-4 py-2 text-right">Bs {{ number_format((float) $plan->monthly_price, 2, ',', '.') }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($plan->included_shipments, 0, ',', '.') }}</td>
                        <td class="whitespace-nowrap px-4 py-2 text-right">Bs {{ number_format((float) $plan->extra_shipment_price, 2, ',', '.') }}</td>
                        <td class="px-4 py-2 text-right">{{ $plan->tenants_count }}</td>
                        <td class="px-4 py-2">{{ $plan->publico ? 'Sí' : 'No' }}</td>
                        <td class="px-4 py-2">
                            <span @class(['rounded px-2 py-0.5 text-xs font-medium', 'bg-green-100 text-green-800' => $plan->activo, 'bg-gray-100 text-gray-600' => ! $plan->activo])>
                                {{ $plan->activo ? 'activo' : 'inactivo' }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-2 text-right">
                            <button wire:click="editar({{ $plan->id }})" class="text-gray-600 hover:underline">Editar</button>
                            <button wire:click="alternarActivo({{ $plan->id }})" class="ml-3 text-gray-600 hover:underline">{{ $plan->activo ? 'Desactivar' : 'Activar' }}</button>
                            @if ($plan->tenants_count === 0)
                                <button wire:click="eliminar({{ $plan->id }})" wire:confirm="¿Eliminar el plan {{ $plan->name }}?" class="ml-3 text-red-600 hover:underline">Eliminar</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-4 py-6 text-center text-gray-500">Todavía no hay planes.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($editandoId !== null)
        <div class="fixed inset-0 z-40 bg-black/20" wire:click="cerrar"></div>
        <aside class="fixed inset-y-0 right-0 z-50 flex w-full max-w-[480px] flex-col bg-white shadow-xl">
            <div class="flex items-center justify-between border-b border-gray-200 px-6 py-4">
                <h2 class="text-lg font-semibold text-gray-900">{{ $editandoId ? 'Editar plan' : 'Nuevo plan' }}</h2>
                <button wire:click="cerrar" class="text-gray-500 hover:text-gray-900" aria-label="Cerrar">
                    <span class="material-symbols-rounded icon">close</span>
                </button>
            </div>
            @php($input = 'mt-1 block w-full rounded border border-gray-300 px-3 py-2 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary')
            <form wire:submit="guardar" class="flex min-h-0 flex-1 flex-col">
                <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                    <div>
                        <label for="p_name" class="block text-sm font-medium text-gray-700">Nombre</label>
                        <input wire:model="form.name" id="p_name" type="text" maxlength="60" placeholder="Básico" class="{{ $input }}">
                        @error('form.name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="p_desc" class="block text-sm font-medium text-gray-700">Descripción corta <span class="font-normal text-gray-500">(opcional)</span></label>
                        <input wire:model="form.descripcion" id="p_desc" type="text" maxlength="255" placeholder="Para couriers que recién empiezan" class="{{ $input }}">
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label for="p_precio" class="block text-sm font-medium text-gray-700">Mensual (Bs)</label>
                            <input wire:model="form.monthly_price" id="p_precio" type="number" step="0.01" min="0" class="{{ $input }}">
                        </div>
                        <div>
                            <label for="p_incl" class="block text-sm font-medium text-gray-700">Guías/mes</label>
                            <input wire:model="form.included_shipments" id="p_incl" type="number" min="0" class="{{ $input }}">
                        </div>
                        <div>
                            <label for="p_extra" class="block text-sm font-medium text-gray-700">Guía extra (Bs)</label>
                            <input wire:model="form.extra_shipment_price" id="p_extra" type="number" step="0.01" min="0" class="{{ $input }}">
                        </div>
                    </div>
                    @foreach (['monthly_price', 'included_shipments', 'extra_shipment_price'] as $c)
                        @error('form.'.$c) <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                    @endforeach
                    <div>
                        <label for="p_feat" class="block text-sm font-medium text-gray-700">Qué incluye <span class="font-normal text-gray-500">(una línea por punto)</span></label>
                        <textarea wire:model="form.caracteristicas" id="p_feat" rows="5" placeholder="Sitio público propio&#10;Cotizador en línea&#10;Hasta 3 sucursales" class="{{ $input }}"></textarea>
                    </div>
                    <div class="flex flex-wrap items-center gap-5 text-sm text-gray-700">
                        <label class="flex items-center gap-2"><input wire:model="form.activo" type="checkbox" class="rounded border-gray-300"> Activo</label>
                        <label class="flex items-center gap-2"><input wire:model="form.publico" type="checkbox" class="rounded border-gray-300"> Mostrar en la landing y el registro</label>
                        <label class="flex items-center gap-2">Orden <input wire:model="form.orden" type="number" min="0" class="w-16 rounded border border-gray-300 px-2 py-1"></label>
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-gray-200 px-6 py-4">
                    <button type="button" wire:click="cerrar" class="rounded border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">Cancelar</button>
                    <button type="submit" class="rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">Guardar</button>
                </div>
            </form>
        </aside>
    @endif
</div>
