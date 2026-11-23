<div>
    <h1 class="mb-6 text-xl font-semibold text-gray-900">Nueva empresa</h1>

    @if ($resultado)
        <div class="max-w-lg rounded-lg bg-white p-6 shadow">
            <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">
                Empresa creada. El dominio es <strong>{{ $resultado['dominio'] }}</strong>.
            </p>
            <p class="mb-2 text-sm text-gray-700">
                Contraseña temporal del administrador (<strong>{{ $resultado['admin']->email }}</strong>) --
                se muestra <strong>una sola vez</strong>, copiala ahora:
            </p>
            <p class="mb-4 rounded bg-gray-100 px-3 py-2 font-mono text-sm text-gray-900">{{ $resultado['password_temporal'] }}</p>
            <a href="{{ route('stageback.empresas.show', $resultado['tenant']) }}"
                class="inline-block rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">
                Ver ficha de la empresa
            </a>
        </div>
    @else
        <div class="mb-6 flex gap-2 text-sm">
            @foreach (['Datos', 'Plan', 'Administrador', 'Confirmación'] as $i => $etiqueta)
                <span @class([
                    'rounded px-3 py-1',
                    'bg-gray-900 text-white' => $paso === $i + 1,
                    'bg-gray-200 text-gray-600' => $paso !== $i + 1,
                ])>{{ $i + 1 }}. {{ $etiqueta }}</span>
            @endforeach
        </div>

        @if ($error)
            <p class="mb-4 max-w-lg rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
        @endif

        <div class="max-w-lg rounded-lg bg-white p-6 shadow">
            @if ($paso === 1)
                <div class="space-y-4">
                    <div>
                        <label for="name" class="block text-sm font-medium text-gray-700">Nombre de la empresa</label>
                        <input wire:model="name" type="text" id="name" autofocus
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                        @error('name') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="slug" class="block text-sm font-medium text-gray-700">Identificador (slug)</label>
                        <input wire:model="slug" type="text" id="slug" placeholder="empresa-acme"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                        <p class="mt-1 text-xs text-gray-500">Solo minúsculas, números y guiones. Define el subdominio.</p>
                        @error('slug') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="customDomain" class="block text-sm font-medium text-gray-700">Dominio propio (opcional)</label>
                        <input wire:model="customDomain" type="text" id="customDomain" placeholder="www.empresa.com"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                        @error('customDomain') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>
            @elseif ($paso === 2)
                <div class="space-y-4">
                    <div>
                        <label for="planId" class="block text-sm font-medium text-gray-700">Plan</label>
                        <select wire:model="planId" id="planId"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                            <option value="">Sin plan todavía</option>
                            @foreach ($planes as $plan)
                                <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                            @endforeach
                        </select>
                        @error('planId') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="status" class="block text-sm font-medium text-gray-700">Estado inicial</label>
                        <select wire:model="status" id="status"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                            <option value="trial">Trial</option>
                            <option value="active">Activa</option>
                        </select>
                        @error('status') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>
            @elseif ($paso === 3)
                <div class="space-y-4">
                    <div>
                        <label for="adminNombre" class="block text-sm font-medium text-gray-700">Nombre del administrador</label>
                        <input wire:model="adminNombre" type="text" id="adminNombre"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                        @error('adminNombre') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                    <div>
                        <label for="adminEmail" class="block text-sm font-medium text-gray-700">Correo del administrador</label>
                        <input wire:model="adminEmail" type="email" id="adminEmail"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                        @error('adminEmail') <span class="text-sm text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>
            @else
                <div class="space-y-2 text-sm text-gray-700">
                    <p><span class="text-gray-500">Nombre:</span> {{ $name }}</p>
                    <p><span class="text-gray-500">Slug:</span> {{ $slug }}</p>
                    <p><span class="text-gray-500">Dominio propio:</span> {{ $customDomain ?: '—' }}</p>
                    <p><span class="text-gray-500">Plan:</span> {{ $planes->firstWhere('id', $planId)?->name ?? 'sin plan' }}</p>
                    <p><span class="text-gray-500">Estado inicial:</span> {{ $status }}</p>
                    <p><span class="text-gray-500">Administrador:</span> {{ $adminNombre }} ({{ $adminEmail }})</p>
                </div>
            @endif

            <div class="mt-6 flex justify-between">
                @if ($paso > 1)
                    <button wire:click="anterior" class="rounded border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50">Anterior</button>
                @else
                    <span></span>
                @endif

                @if ($paso < 4)
                    <button wire:click="siguiente" class="rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Siguiente</button>
                @else
                    <button wire:click="confirmar" class="rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Crear empresa</button>
                @endif
            </div>
        </div>
    @endif
</div>
