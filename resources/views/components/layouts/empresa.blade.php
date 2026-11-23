<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Panel' }} -- {{ tenant('name') }}</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="min-h-screen bg-[#f2f7fa] font-sans text-ink antialiased">
    @php
        // StageADMIN (sección 9 de la spec de pantallas): mismo menú lateral, solo con lo que ya existe.
        $navItems = [
            ['route' => 'empresa.panel', 'activo' => 'empresa.panel', 'icon' => 'dashboard', 'label' => 'Inicio'],
            ['route' => 'empresa.servicios', 'activo' => 'empresa.servicios', 'icon' => 'local_shipping', 'label' => 'Servicios'],
            ['route' => 'empresa.tarifarios', 'activo' => 'empresa.tarifarios*', 'icon' => 'request_quote', 'label' => 'Tarifarios'],
        ];
        $usuario = auth('web')->user();
    @endphp

    <aside class="fixed inset-y-0 left-0 z-30 flex w-[230px] flex-col border-r border-[#dce8ef] bg-white">
        <a href="{{ route('empresa.panel') }}" class="flex h-16 items-center gap-2.5 border-b border-[#dce8ef] px-4">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] bg-web-blue text-sm font-extrabold text-white">{{ mb_substr(tenant('name') ?? 'E', 0, 1) }}</span>
            <span class="truncate font-extrabold text-ink">{{ tenant('name') }}</span>
        </a>
        <nav class="flex flex-col gap-0.5 p-2.5">
            @foreach ($navItems as $item)
                <a href="{{ route($item['route']) }}" @class([
                    'flex min-h-[40px] items-center gap-2.5 rounded-lg px-3 text-sm font-semibold',
                    'bg-[#e8f0f8] text-web-blue' => request()->routeIs($item['activo']),
                    'text-[#435c6f] hover:bg-[#f2f7fa]' => ! request()->routeIs($item['activo']),
                ])>
                    <span class="material-symbols-rounded icon text-[20px]">{{ $item['icon'] }}</span>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
        <div class="mt-auto border-t border-[#dce8ef] p-3 text-sm">
            <div class="truncate font-semibold text-ink">{{ $usuario->name }}</div>
            <div class="truncate text-xs text-muted">{{ $usuario->email }}</div>
            <div class="mt-2 flex gap-3 text-xs">
                <a href="{{ route('empresa.password') }}" class="font-semibold text-web-blue hover:underline">Contraseña</a>
                <a href="{{ route('web.home') }}" target="_blank" class="font-semibold text-web-blue hover:underline">Ver sitio</a>
                <form method="POST" action="{{ route('empresa.logout') }}" class="ml-auto">
                    @csrf
                    <button class="font-semibold text-muted hover:text-ink">Salir</button>
                </form>
            </div>
        </div>
    </aside>

    <main class="ml-[230px] min-w-0 px-8 py-8">
        {{ $slot }}
    </main>

    @livewireScripts
</body>
</html>
