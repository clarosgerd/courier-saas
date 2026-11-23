<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>StageBACK</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="bg-app-bg font-sans text-ink antialiased">
    <header class="bg-backoffice text-white">
        <div class="mx-auto flex max-w-6xl items-center justify-between px-4 py-3">
            <span class="font-semibold">StageBACK</span>
            <nav class="flex gap-1 text-sm">
                @foreach ([
                    'stageback.empresas.' => ['route' => 'stageback.empresas.index', 'label' => 'Empresas'],
                    'stageback.monitoreo.' => ['route' => 'stageback.monitoreo.index', 'label' => 'Monitoreo'],
                    'stageback.catalogos.' => ['route' => 'stageback.catalogos.index', 'label' => 'Catálogos'],
                ] as $prefijo => $item)
                    <a href="{{ route($item['route']) }}"
                        @class([
                            'rounded px-3 py-1.5',
                            'bg-backoffice-active font-medium' => request()->routeIs($prefijo.'*'),
                            'hover:bg-backoffice-active/60' => ! request()->routeIs($prefijo.'*'),
                        ])>{{ $item['label'] }}</a>
                @endforeach
            </nav>
            <form method="POST" action="{{ route('stageback.logout') }}">
                @csrf
                <button type="submit" class="rounded px-3 py-1.5 text-sm hover:bg-backoffice-active/60">Salir</button>
            </form>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 py-6">
        {{ $slot }}
    </main>

    @livewireScripts
</body>
</html>
