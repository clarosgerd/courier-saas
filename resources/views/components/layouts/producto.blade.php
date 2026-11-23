<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Stage -- software para empresas courier' }}</title>
    @vite(['resources/css/app.css'])
    @livewireStyles
</head>
<body class="bg-white font-sans text-ink antialiased">
    {{-- Landing del producto (dominio pelado), no de una empresa: nada de tenant() acá. --}}
    <header class="sticky top-0 z-40 flex h-[76px] items-center gap-9 border-b border-[#dce8ef] bg-white/95 px-6 backdrop-blur">
        <a href="{{ route('producto.landing') }}" class="flex items-center gap-2.5">
            <span class="grid h-9 w-9 shrink-0 place-items-center rounded-[10px] bg-primary text-sm font-extrabold text-white">S</span>
            <span class="font-extrabold text-ink">Stage</span>
        </a>
        <nav class="ml-auto hidden items-center gap-7 text-sm font-semibold text-[#435c6f] sm:flex">
            <a href="{{ route('producto.landing') }}#modulos" class="hover:text-primary">Qué incluye</a>
            <a href="{{ route('producto.landing') }}#como-funciona" class="hover:text-primary">Cómo funciona</a>
        </nav>
        <a href="{{ route('producto.registro') }}"
            class="inline-flex h-[42px] items-center rounded-lg bg-accent px-4 text-sm font-bold text-white hover:opacity-90">
            Registrar mi empresa
        </a>
    </header>

    <main>
        {{ $slot }}
    </main>

    <footer class="border-t border-[#dce8ef] bg-[#f7fafc] px-6 py-10">
        <div class="mx-auto flex max-w-5xl flex-col items-center gap-2 text-center text-sm text-muted">
            <span class="font-extrabold text-ink">Stage</span>
            <p>Plataforma para empresas courier en Bolivia.</p>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
