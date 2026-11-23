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
    @php
        // Sidebar + topbar oscuro (#202d3a) -- estructura real de
        // `.internal-shell.backoffice` del prototipo Figma Make, no una barra
        // superior sola. "Ficha de empresa" no es un item de nav persistente
        // acá (a diferencia del prototipo): se llega desde una fila de la
        // tabla de Empresas, no desde el menú.
        $navItems = [
            ['prefix' => 'stageback.empresas.', 'route' => 'stageback.empresas.index', 'icon' => 'domain', 'label' => 'Empresas'],
            ['prefix' => 'stageback.solicitudes.', 'route' => 'stageback.solicitudes.index', 'icon' => 'how_to_reg', 'label' => 'Solicitudes',
                'badge' => \App\Models\SolicitudEmpresa::pendientes()->count()],
            ['prefix' => 'stageback.planes.', 'route' => 'stageback.planes.index', 'icon' => 'workspace_premium', 'label' => 'Planes'],
            ['prefix' => 'stageback.monitoreo.','route' => 'stageback.monitoreo.index', 'icon' => 'monitor_heart', 'label' => 'Monitoreo'],
            ['prefix' => 'stageback.catalogos.', 'route' => 'stageback.catalogos.index', 'icon' => 'category', 'label' => 'Catálogos globales'],
        ];

        $admin = auth('super_admin_web')->user();
        $iniciales = collect(explode(' ', $admin->name))->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('');
    @endphp

    <div class="flex min-h-screen">
        <aside class="fixed inset-y-0 left-0 z-30 flex w-[246px] flex-col overflow-y-auto bg-backoffice text-white">
            <div class="flex items-center gap-2.5 px-4 pb-4 pt-[18px]">
                <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] bg-primary text-sm font-extrabold">S</span>
                <div class="flex flex-col">
                    <b class="text-base text-white">StageBackOffice</b>
                    <small class="text-[8px] font-extrabold tracking-wider text-white/60">PLATAFORMA STAGE</small>
                </div>
            </div>

            <nav class="flex flex-col gap-0.5 px-2.5 py-2">
                @foreach ($navItems as $item)
                    <a href="{{ route($item['route']) }}"
                        @class([
                            'flex min-h-[40px] items-center gap-2.5 rounded-lg px-3 text-[11px] font-semibold',
                            'bg-backoffice-active text-white' => request()->routeIs($item['prefix'].'*'),
                            'text-[#bac7d1] hover:bg-backoffice-active/60' => ! request()->routeIs($item['prefix'].'*'),
                        ])>
                        <span class="material-symbols-rounded icon text-[21px]">{{ $item['icon'] }}</span>
                        <span>{{ $item['label'] }}</span>
                        @if (! empty($item['badge']))
                            <span class="ml-auto rounded-full bg-accent px-2 text-[10px] font-extrabold text-white">{{ $item['badge'] }}</span>
                        @endif
                    </a>
                @endforeach
            </nav>
        </aside>

        <div class="ml-[246px] min-w-0 flex-1">
            <header class="sticky top-0 z-20 flex h-16 items-center justify-end gap-3 border-b border-white/10 bg-backoffice px-6 text-white">
                <div class="flex items-center gap-2 pl-1">
                    <span class="grid h-[34px] w-[34px] place-items-center rounded-full bg-[#3b4b59] text-[10px] font-extrabold text-white">
                        {{ $iniciales }}
                    </span>
                    <div class="flex flex-col">
                        <b class="text-[10px]">{{ $admin->name }}</b>
                        <small class="text-[8px] text-white/60">Administrador global</small>
                    </div>
                </div>
                <form method="POST" action="{{ route('stageback.logout') }}">
                    @csrf
                    <button type="submit" class="grid h-9 w-9 place-items-center rounded-full text-white/70 hover:bg-white/10" title="Salir">
                        <span class="material-symbols-rounded icon text-[20px]">logout</span>
                    </button>
                </form>
            </header>

            <main class="mx-auto max-w-[1580px] px-6 py-6">
                {{ $slot }}
            </main>
        </div>
    </div>

    @livewireScripts
</body>
</html>
