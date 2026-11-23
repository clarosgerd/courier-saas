<div class="rounded-xl border border-line bg-white p-6 shadow-sm">
    <h1 class="text-lg font-bold text-ink">Panel de la empresa</h1>
    <p class="mt-1 text-sm text-muted">Ingresá con tu usuario administrador.</p>

    @if ($error)
        <p class="mt-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
    @endif

    <form wire:submit="login" class="mt-5 space-y-4">
        <div>
            <label for="email" class="block text-xs font-semibold text-muted">Correo</label>
            <input wire:model="email" id="email" type="email" autocomplete="username" autofocus
                class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue">
        </div>
        <div>
            <label for="password" class="block text-xs font-semibold text-muted">Contraseña</label>
            <input wire:model="password" id="password" type="password" autocomplete="current-password"
                class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue">
        </div>
        <button type="submit" wire:loading.attr="disabled"
            class="w-full rounded-lg bg-web-blue px-6 py-3 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60">
            Ingresar
        </button>
    </form>
</div>
