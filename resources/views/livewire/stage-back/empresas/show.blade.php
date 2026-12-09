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

    @if ($avisoPlan)
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ $avisoPlan }}</p>
    @endif

    @if ($error)
        <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    @if ($editando)
        <form wire:submit="guardar" class="mb-6 space-y-4 rounded-lg bg-white p-6 shadow">
            <div>
                <label for="name" class="block text-sm font-medium text-gray-700">Nombre</label>
                <input wire:model="name" type="text" id="name"
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-primary focus:ring-primary">
                @error('name') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
            </div>
            <div>
                <label for="planId" class="block text-sm font-medium text-gray-700">Plan</label>
                <select wire:model="planId" id="planId"
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-primary focus:ring-primary">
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
                    class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-primary focus:ring-primary">
                @error('customDomain') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-dark">Guardar</button>
                <button type="button" wire:click="$set('editando', false)" class="rounded border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">Cancelar</button>
            </div>
        </form>
    @else
        <div class="mb-6 grid grid-cols-2 gap-4 rounded-lg bg-white p-6 shadow sm:grid-cols-4">
            <div>
                <div class="text-xs uppercase text-gray-500">Dominio</div>
                <div class="mt-1 text-sm text-gray-900">{{ $dominio }}</div>
                <div class="mt-1 flex gap-3 text-xs">
                    <a href="{{ $sitioUrl }}" target="_blank" class="inline-flex items-center gap-0.5 text-primary hover:underline">
                        Sitio público <span class="material-symbols-rounded icon text-[14px]">open_in_new</span>
                    </a>
                    <a href="{{ $panelUrl }}" target="_blank" class="inline-flex items-center gap-0.5 text-primary hover:underline">
                        StageADMIN <span class="material-symbols-rounded icon text-[14px]">open_in_new</span>
                    </a>
                </div>
            </div>
            <div>
                <div class="text-xs uppercase text-gray-500">Dominio propio</div>
                <div class="mt-1 text-sm text-gray-900">{{ $tenant->custom_domain ?? '—' }}</div>
            </div>
            <div>
                <div class="text-xs uppercase text-gray-500">Alta</div>
                <div class="mt-1 text-sm text-gray-900">{{ $tenant->created_at->format('d/m/Y') }}</div>
            </div>
            <div>
                <div class="text-xs uppercase text-gray-500">Origen</div>
                <div class="mt-1 text-sm text-gray-900">{{ $solicitud ? 'Registro público' : 'Alta desde StageBACK' }}</div>
            </div>
        </div>
    @endif

    <div class="mb-6 rounded-lg bg-white p-6 shadow">
        <div class="mb-4 flex items-baseline justify-between">
            <h2 class="text-sm font-semibold uppercase text-gray-500">Uso de {{ now()->locale('es')->translatedFormat('F Y') }}</h2>
            <span class="text-xs text-gray-500">Solo medición: el cobro del SaaS todavía no está activo.</span>
        </div>
        @if ($uso === null)
            <p class="text-sm text-amber-700">No se pudo leer la base de datos de la empresa.</p>
        @elseif (! $uso['plan'])
            <p class="text-sm text-gray-700">
                <strong>Sin plan asignado</strong> · {{ number_format($uso['guias_creadas'], 0, ',', '.') }} guías este mes.
                <button wire:click="editar" class="ml-1 text-primary hover:underline">Asignar plan</button>
            </p>
        @else
            @php
                $incluidas = $uso['plan']['included_shipments'];
                $porcentaje = $incluidas > 0 ? min(100, round($uso['guias_creadas'] * 100 / $incluidas)) : 100;
            @endphp
            <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                <div class="text-gray-900">
                    <strong>{{ number_format($uso['guias_creadas'], 0, ',', '.') }} de {{ number_format($incluidas, 0, ',', '.') }} guías</strong>
                    <span class="text-gray-500">incluidas en {{ $uso['plan']['name'] }}</span>
                </div>
                @if ($uso['excedente'] > 0)
                    <div class="text-amber-700">
                        +{{ number_format($uso['excedente'], 0, ',', '.') }} de excedente ·
                        Bs {{ number_format($uso['cargo_excedente_estimado'], 2, ',', '.') }} estimado
                        (Bs {{ number_format((float) $uso['plan']['extra_shipment_price'], 2, ',', '.') }} c/u)
                    </div>
                @else
                    <div class="text-gray-500">Sin excedente</div>
                @endif
            </div>
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100">
                <div @class(['h-full rounded-full', 'bg-primary' => $uso['excedente'] === 0, 'bg-amber-500' => $uso['excedente'] > 0])
                    style="width: {{ $porcentaje }}%"></div>
            </div>
        @endif
    </div>

    @if ($passwordRegenerada)
        <div class="mb-6 rounded-lg bg-white p-6 shadow">
            @if ($passwordRegenerada['correo_enviado'])
                <p class="mb-2 text-sm text-gray-700">
                    Contraseña temporal nueva para <strong>{{ $passwordRegenerada['email'] }}</strong>, enviada por correo.
                    Se muestra <strong>una sola vez</strong>:
                </p>
            @else
                <p class="mb-2 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <strong>No se pudo enviar el correo</strong> a {{ $passwordRegenerada['email'] }}. Copiá la contraseña
                    temporal (se muestra <strong>una sola vez</strong>) y enviásela a mano:
                </p>
            @endif
            <p class="rounded bg-gray-100 px-3 py-2 font-mono text-sm text-gray-900">{{ $passwordRegenerada['password_temporal'] }}</p>
        </div>
    @endif

    <div class="mb-6 rounded-lg bg-white p-6 shadow">
        <h2 class="mb-4 text-sm font-semibold uppercase text-gray-500">Administradores</h2>
        @if ($administradores === null)
            <p class="text-sm text-red-700">No se pudo leer la base de datos de esta empresa.</p>
        @else
            @forelse ($administradores as $admin)
                <div wire:key="admin-{{ $admin->id }}" class="flex items-center justify-between border-b border-gray-100 py-2 text-sm last:border-0">
                    <div>
                        <span class="font-medium text-gray-900">{{ $admin->name }}</span>
                        <span class="ml-1 text-gray-500">{{ $admin->email }}</span>
                        @unless ($admin->is_active)
                            <span class="ml-1 rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-600">inactivo</span>
                        @endunless
                        @if ($admin->debe_cambiar_password)
                            <span class="ml-1 rounded bg-amber-100 px-2 py-0.5 text-xs text-amber-800">con contraseña temporal</span>
                        @endif
                    </div>
                    <button wire:click="regenerarPassword({{ $admin->id }})"
                        wire:confirm="Se genera una contraseña temporal nueva para {{ $admin->email }} y la actual deja de funcionar. ¿Continuar?"
                        class="rounded border border-gray-300 px-3 py-1.5 text-xs hover:bg-gray-50">
                        Regenerar contraseña
                    </button>
                </div>
            @empty
                <p class="text-sm text-gray-500">Esta empresa no tiene ningún administrador.</p>
            @endforelse
        @endif
    </div>

    @if ($solicitud)
        <div class="mb-6 rounded-lg bg-white p-6 shadow">
            <h2 class="mb-4 text-sm font-semibold uppercase text-gray-500">Solicitud de registro</h2>
            <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                <div>
                    <dt class="text-xs uppercase text-gray-500">Contacto</dt>
                    <dd class="mt-1 text-gray-900">{{ $solicitud->contacto_nombre }}<br><span class="text-gray-500">{{ $solicitud->email }}</span></dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Teléfono · Ciudad</dt>
                    <dd class="mt-1 text-gray-900">{{ collect([$solicitud->telefono, $solicitud->ciudad])->filter()->implode(' · ') ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Recibida</dt>
                    <dd class="mt-1 text-gray-900">{{ $solicitud->created_at->format('d/m/Y H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Aprobada por</dt>
                    <dd class="mt-1 text-gray-900">{{ $solicitud->revisor?->name ?? '—' }}<br><span class="text-gray-500">{{ $solicitud->revisado_at?->format('d/m/Y H:i') }}</span></dd>
                </div>
            </dl>
            @if ($solicitud->mensaje)
                <p class="mt-4 rounded bg-gray-50 px-3 py-2 text-sm text-gray-700">“{{ $solicitud->mensaje }}”</p>
            @endif
        </div>
    @endif

    <div class="rounded-lg bg-white p-6 shadow">
        <h2 class="mb-4 text-sm font-semibold uppercase text-gray-500">Historial</h2>
        @forelse ($historial as $actividad)
            <div wire:key="activity-{{ $actividad->id }}" class="border-b border-gray-100 py-2 text-sm last:border-0">
                <span class="text-gray-500">{{ $actividad->created_at->format('d/m/Y H:i') }}</span>
                — <span class="font-medium">{{ $actividad->event }}</span>
                @if (! $actividad->attribute_changes && $actividad->description !== $actividad->event)
                    <span class="ml-1 text-gray-600">{{ $actividad->description }}</span>
                @endif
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
