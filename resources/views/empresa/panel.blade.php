<x-layouts.empresa title="Inicio">
    @php($usuario = auth('web')->user())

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
            <b class="text-ink">Para que tu cotizador en línea muestre precios</b> necesitás al menos un
            <a href="{{ route('empresa.servicios') }}" class="font-semibold text-web-blue hover:underline">servicio</a>
            visible para clientes y un
            <a href="{{ route('empresa.tarifarios') }}" class="font-semibold text-web-blue hover:underline">tarifario</a>
            vigente con precios por ruta.
        </div>
    @endif
</x-layouts.empresa>
