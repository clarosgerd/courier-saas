<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ tenant('name') }} -- Panel</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-[#f2f7fa] font-sans text-ink antialiased">
    @php($usuario = auth('web')->user())

    <header class="flex h-16 items-center gap-4 border-b border-[#dce8ef] bg-white px-6">
        <span class="grid h-9 w-9 place-items-center rounded-[10px] bg-web-blue text-sm font-extrabold text-white">{{ mb_substr(tenant('name'), 0, 1) }}</span>
        <span class="font-extrabold text-ink">{{ tenant('name') }}</span>
        <div class="ml-auto flex items-center gap-4 text-sm">
            <span class="hidden text-muted sm:inline">{{ $usuario->name }}</span>
            <a href="{{ route('empresa.password') }}" class="font-semibold text-web-blue hover:underline">Cambiar contraseña</a>
            <form method="POST" action="{{ route('empresa.logout') }}">
                @csrf
                <button class="font-semibold text-muted hover:text-ink">Salir</button>
            </form>
        </div>
    </header>

    <main class="mx-auto max-w-5xl px-6 py-10">
        @if (session('estado'))
            <p class="mb-6 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('estado') }}</p>
        @endif

        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-bold text-ink">Hola, {{ \Illuminate\Support\Str::before($usuario->name, ' ') }}</h1>
            @if (tenant('status') === 'trial')
                <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">Período de prueba</span>
            @endif
        </div>
        <p class="mt-1 text-sm text-muted">
            Tu sitio público:
            <a href="{{ route('web.home') }}" target="_blank" class="font-semibold text-web-blue hover:underline">{{ request()->getHost() }}</a>
        </p>

        <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($conteos as $c)
                <div class="rounded-xl border border-line bg-white p-5">
                    <span class="material-symbols-rounded icon text-[26px] text-web-blue">{{ $c['icon'] }}</span>
                    <div class="mt-3 text-3xl font-extrabold text-ink">{{ $c['valor'] }}</div>
                    <div class="text-sm text-muted">{{ $c['label'] }}</div>
                </div>
            @endforeach
        </div>

        @if ($conteos[0]['valor'] === 0 || $conteos[1]['valor'] === 0)
            <div class="mt-8 rounded-xl border border-line bg-white p-5 text-sm text-muted">
                <b class="text-ink">Para que tu cotizador en línea muestre precios</b> necesitás al menos un servicio visible
                para clientes y un tarifario vigente con precios por ruta. La carga desde este panel todavía no está disponible
                -- pedíselo a soporte mientras tanto.
            </div>
        @endif
    </main>
</body>
</html>
