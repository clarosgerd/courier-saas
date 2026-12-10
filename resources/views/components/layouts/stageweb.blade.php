<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ tenant('name') ?? 'Courier' }}</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="bg-white font-sans text-ink antialiased">
    @php
        $marca = tenant('name') ?? 'Courier';
        $inicial = mb_substr($marca, 0, 1);
    @endphp

    <header class="sticky top-0 z-40 flex h-[76px] items-center gap-9 border-b border-[#dce8ef] bg-white/95 px-6 backdrop-blur">
        <a href="{{ route('web.home') }}" class="flex items-center gap-2.5">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] bg-web-blue text-sm font-extrabold text-white">{{ $inicial }}</span>
            <span class="font-extrabold text-ink">{{ $marca }}</span>
        </a>
        <nav class="ml-auto hidden items-center gap-7 text-sm font-semibold text-[#435c6f] sm:flex">
            <a href="#servicios" class="hover:text-web-blue">Servicios</a>
            <a href="#sucursales" class="hover:text-web-blue">Sucursales</a>
            <a href="#tracking" class="hover:text-web-blue">Rastrear envío</a>
        </nav>
        <a href="#tracking"
            class="inline-flex h-[42px] items-center gap-2 rounded-lg border border-[#bfd0dc] px-4 text-sm font-bold text-web-blue hover:bg-[#f2f7fa]">
            <span class="material-symbols-rounded icon text-[18px]">location_searching</span> Rastrear
        </a>
        {{-- StageCLI: el portal del cliente (ingreso con código por WhatsApp). --}}
        <a href="{{ route('empresa.stagecli', ['ruta' => 'ingreso']) }}" class="hidden text-sm font-semibold text-[#435c6f] hover:text-web-blue sm:inline">Ingresar</a>
        <a href="{{ route('empresa.stagecli', ['ruta' => 'registro']) }}"
            class="inline-flex h-[42px] items-center rounded-lg bg-web-blue px-4 text-sm font-bold text-white hover:brightness-95">
            Crear cuenta
        </a>
    </header>

    <main>
        {{ $slot }}
    </main>

    <footer class="border-t border-[#dce8ef] bg-[#f7fafc] px-6 py-10">
        <div class="mx-auto flex max-w-5xl flex-col items-center gap-2 text-center text-sm text-muted">
            <span class="font-extrabold text-ink">{{ $marca }}</span>
            <p>Powered by Stage.</p>
            <a href="{{ route('empresa.stageadmin') }}" class="text-xs text-muted hover:text-web-blue">Acceso del equipo</a>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
