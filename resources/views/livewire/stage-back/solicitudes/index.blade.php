<div>
    <div class="mb-6 flex items-center justify-between">
        <h1 class="text-xl font-semibold text-gray-900">Solicitudes de registro</h1>
        <select wire:model.live="estado" class="rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
            <option value="pendiente">Pendientes</option>
            <option value="aprobada">Aprobadas</option>
            <option value="rechazada">Rechazadas</option>
            <option value="">Todas</option>
        </select>
    </div>

    @if ($aprobada)
        <div class="mb-6 max-w-2xl rounded-lg bg-white p-6 shadow">
            <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">
                <strong>{{ $aprobada['empresa'] }}</strong> creada en <strong>{{ $aprobada['dominio'] }}</strong> (trial, {{ $aprobada['plan'] ? 'plan '.$aprobada['plan'] : 'sin plan' }}).
            </p>
            @if ($aprobada['correo_enviado'])
                <p class="mb-2 text-sm text-gray-700">
                    Se envió el acceso por correo a <strong>{{ $aprobada['email'] }}</strong>. Contraseña temporal
                    (se muestra <strong>una sola vez</strong>, por si hace falta reenviarla):
                </p>
            @else
                <p class="mb-2 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <strong>No se pudo enviar el correo</strong> a {{ $aprobada['email'] }}. Copiá la contraseña temporal
                    (se muestra <strong>una sola vez</strong>) y enviásela a mano:
                </p>
            @endif
            <p class="mb-4 rounded bg-gray-100 px-3 py-2 font-mono text-sm text-gray-900">{{ $aprobada['password_temporal'] }}</p>
            <a href="{{ route('stageback.empresas.show', $aprobada['tenant_id']) }}"
                class="inline-block rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">
                Ver ficha de la empresa
            </a>
        </div>
    @endif

    @if ($error)
        <p class="mb-4 max-w-2xl rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    <div class="overflow-x-auto rounded-lg bg-white shadow">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Empresa</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Contacto</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Plan</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Estado</th>
                    <th class="px-4 py-2 text-left font-medium text-gray-500">Recibida</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($solicitudes as $solicitud)
                    <tr wire:key="solicitud-{{ $solicitud->id }}" class="align-top">
                        <td class="px-4 py-3">
                            <div class="font-medium text-gray-900">{{ $solicitud->nombre_empresa }}</div>
                            <div class="text-gray-500">{{ $solicitud->slug }}.{{ $dominioCentral }}</div>
                            @if ($solicitud->mensaje)
                                <div class="mt-1 max-w-sm text-xs text-gray-500">“{{ $solicitud->mensaje }}”</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-gray-700">
                            <div>{{ $solicitud->contacto_nombre }}</div>
                            <div class="text-gray-500">{{ $solicitud->email }}</div>
                            @if ($solicitud->telefono || $solicitud->ciudad)
                                <div class="text-gray-500">{{ collect([$solicitud->telefono, $solicitud->ciudad])->filter()->implode(' · ') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            @if ($solicitud->estado === 'pendiente')
                                <select wire:model="planes.{{ $solicitud->id }}" aria-label="Plan para {{ $solicitud->nombre_empresa }}"
                                    class="rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary">
                                    <option value="">Sin plan</option>
                                    @foreach ($listaPlanes as $plan)
                                        <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                    @endforeach
                                </select>
                                <div class="mt-1 text-xs text-gray-500">Pidió: {{ $solicitud->plan?->name ?? 'no eligió' }}</div>
                            @else
                                <span class="text-gray-700">{{ $solicitud->plan?->name ?? '—' }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <span @class([
                                'rounded px-2 py-0.5 text-xs font-medium',
                                'bg-amber-100 text-amber-800' => $solicitud->estado === 'pendiente',
                                'bg-green-100 text-green-800' => $solicitud->estado === 'aprobada',
                                'bg-red-100 text-red-800' => $solicitud->estado === 'rechazada',
                            ])>{{ $solicitud->estado }}</span>
                            @if ($solicitud->revisado_at)
                                <div class="mt-1 text-xs text-gray-500">
                                    {{ $solicitud->revisor?->name ?? '—' }}, {{ $solicitud->revisado_at->format('d/m/Y') }}
                                </div>
                            @endif
                            @if ($solicitud->motivo_rechazo)
                                <div class="mt-1 max-w-xs text-xs text-gray-500">{{ $solicitud->motivo_rechazo }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-gray-500">{{ $solicitud->created_at->format('d/m/Y H:i') }}</td>
                        <td class="px-4 py-3 text-right">
                            @if ($solicitud->estado === 'pendiente')
                                @if ($rechazandoId === $solicitud->id)
                                    <div class="ml-auto flex max-w-xs flex-col gap-2">
                                        <textarea wire:model="motivoRechazo" rows="2" placeholder="Motivo del rechazo"
                                            class="block w-full rounded border-gray-300 text-sm shadow-sm focus:border-primary focus:ring-primary"></textarea>
                                        @error('motivoRechazo') <p class="text-left text-xs text-red-600">{{ $message }}</p> @enderror
                                        <div class="flex justify-end gap-2">
                                            <button wire:click="cancelarRechazo" class="rounded px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-100">Cancelar</button>
                                            <button wire:click="rechazar" class="rounded bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700">Rechazar</button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex justify-end gap-2 whitespace-nowrap">
                                        <button wire:click="iniciarRechazo({{ $solicitud->id }})"
                                            class="rounded px-3 py-1.5 text-sm text-gray-600 hover:bg-gray-100">Rechazar</button>
                                        <button wire:click="aprobar({{ $solicitud->id }})" wire:loading.attr="disabled"
                                            wire:confirm="Se va a crear la empresa {{ $solicitud->nombre_empresa }} con su base de datos. ¿Continuar?"
                                            class="rounded bg-primary px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-dark disabled:opacity-60">
                                            <span wire:loading.remove wire:target="aprobar({{ $solicitud->id }})">Aprobar</span>
                                            <span wire:loading wire:target="aprobar({{ $solicitud->id }})">Creando…</span>
                                        </button>
                                    </div>
                                @endif
                            @elseif ($solicitud->tenant_id)
                                <a href="{{ route('stageback.empresas.show', $solicitud->tenant_id) }}" class="text-gray-600 hover:underline">Ver empresa</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-6 text-center text-gray-500">No hay solicitudes en este estado.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
