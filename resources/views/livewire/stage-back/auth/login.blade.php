<div class="flex min-h-screen items-center justify-center px-4">
        <div class="w-full max-w-sm rounded-lg bg-white p-8 shadow">
            <h1 class="mb-6 text-center text-xl font-semibold text-gray-900">StageBACK</h1>

            @if ($error)
                <p class="mb-4 rounded bg-red-50 px-3 py-2 text-sm text-red-700">{{ $error }}</p>
            @endif

            <form wire:submit="login" class="space-y-4">
                <div>
                    <label for="email" class="block text-sm font-medium text-gray-700">Correo</label>
                    <input wire:model="email" type="email" id="email" required autofocus
                        class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                </div>
                <div>
                    <label for="password" class="block text-sm font-medium text-gray-700">Contraseña</label>
                    <input wire:model="password" type="password" id="password" required
                        class="mt-1 block w-full rounded border-gray-300 shadow-sm focus:border-gray-500 focus:ring-gray-500">
                </div>
                <button type="submit"
                    class="w-full rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">
                    Ingresar
                </button>
            </form>
        </div>
</div>
