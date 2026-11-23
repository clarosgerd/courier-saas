<div class="rounded-xl border border-line bg-white p-6 shadow-sm">
    <h1 class="text-lg font-bold text-ink">Cambiar contraseña</h1>
    @if ($obligatorio)
        <p class="mt-2 rounded bg-amber-50 px-3 py-2 text-sm text-amber-800">
            Estás usando una contraseña temporal. Elegí una propia para continuar.
        </p>
    @endif

    <form wire:submit="guardar" class="mt-5 space-y-4">
        @foreach ([
            ['actual', $obligatorio ? 'Contraseña temporal' : 'Contraseña actual', 'current-password'],
            ['nueva', 'Nueva contraseña', 'new-password'],
            ['nueva_confirmation', 'Repetí la nueva contraseña', 'new-password'],
        ] as [$campo, $etiqueta, $autocomplete])
            <div>
                <label for="{{ $campo }}" class="block text-xs font-semibold text-muted">{{ $etiqueta }}</label>
                <input wire:model="{{ $campo }}" id="{{ $campo }}" type="password" autocomplete="{{ $autocomplete }}"
                    class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue">
                @error($campo) <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
            </div>
        @endforeach
        <p class="text-xs text-muted">Mínimo 10 caracteres, con letras y números.</p>

        <button type="submit" wire:loading.attr="disabled"
            class="w-full rounded-lg bg-web-blue px-6 py-3 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60">
            Guardar contraseña
        </button>
    </form>

    @unless ($obligatorio)
        <a href="{{ route('empresa.panel') }}" class="mt-4 block text-center text-sm font-semibold text-web-blue hover:underline">Volver al panel</a>
    @endunless
</div>
