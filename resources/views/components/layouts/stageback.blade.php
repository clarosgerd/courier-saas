<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>StageBACK</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="bg-gray-100 font-sans antialiased">
    <header class="bg-gray-900 text-white">
        <div class="mx-auto flex max-w-6xl items-center justify-between px-4 py-3">
            <span class="font-semibold">StageBACK</span>
            <nav class="flex gap-4 text-sm">
                <a href="{{ route('stageback.empresas.index') }}" class="hover:underline">Empresas</a>
                <a href="{{ route('stageback.monitoreo.index') }}" class="hover:underline">Monitoreo</a>
                <a href="{{ route('stageback.catalogos.index') }}" class="hover:underline">Catálogos</a>
            </nav>
            <form method="POST" action="{{ route('stageback.logout') }}">
                @csrf
                <button type="submit" class="text-sm hover:underline">Salir</button>
            </form>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 py-6">
        {{ $slot }}
    </main>

    @livewireScripts
</body>
</html>
