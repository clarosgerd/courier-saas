<x-layouts.stageweb>
    <section class="px-6 py-20 text-white sm:py-28" style="background: linear-gradient(120deg, var(--color-web-navy) 0%, var(--color-web-blue) 100%);">
        <div class="mx-auto max-w-3xl text-center">
            <span class="inline-flex items-center gap-2 text-xs font-extrabold uppercase tracking-widest text-[#b9d8eb]">
                <span class="h-1.5 w-1.5 rounded-full bg-[#55d581]"></span> Envíos a toda Bolivia
            </span>
            <h1 class="mt-4 text-4xl font-extrabold leading-tight tracking-tight sm:text-5xl">
                Movemos lo que te importa, <span class="text-accent">hasta donde importa</span>.
            </h1>
            <p class="mx-auto mt-5 max-w-xl text-base text-[#c8ddea]">
                Rastrea tu envío o cotiza en segundos, sin necesidad de crear una cuenta.
            </p>
            <div class="mt-8 flex flex-wrap justify-center gap-3">
                <a href="#tracking" class="inline-flex h-[50px] items-center gap-2 rounded-lg bg-accent px-6 font-extrabold text-white hover:opacity-90">
                    Rastrear mi envío
                    <span class="material-symbols-rounded icon text-[18px]">arrow_forward</span>
                </a>
                <a href="#servicios" class="inline-flex h-[50px] items-center rounded-lg border border-white/40 bg-white/5 px-6 font-extrabold text-white hover:bg-white/10">
                    Conocer servicios
                </a>
            </div>
        </div>
    </section>

    <section id="servicios" class="px-6 py-16">
        <div class="mx-auto max-w-5xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Nuestros servicios</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">Una solución para cada tipo de envío</h2>

            @if ($servicios->isEmpty())
                <p class="mt-6 rounded-lg border border-line bg-app-bg px-4 py-6 text-center text-sm text-muted">
                    Todavía no hay servicios publicados.
                </p>
            @else
                <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($servicios as $servicio)
                        <article class="rounded-xl border border-line bg-white p-5 shadow-sm">
                            <h3 class="font-bold text-ink">{{ $servicio->nombre }}</h3>
                            <p class="mt-1 text-sm text-muted">
                                @if ($servicio->horas_compromiso)
                                    Compromiso de entrega: {{ $servicio->horas_compromiso }}h
                                @else
                                    {{ ucfirst(strtolower($servicio->ambito)) }}
                                @endif
                            </p>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <section id="tracking" class="bg-[#f2f7fa] px-6 py-16">
        <div class="mx-auto max-w-2xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Seguimiento en tiempo real</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">¿Dónde está tu envío?</h2>
            <p class="mt-2 text-sm text-muted">Ingresá el número de guía o de pieza, sin iniciar sesión.</p>
            <livewire:stage-web.tracking-widget />
        </div>
    </section>

    <section id="cotizador" class="px-6 py-16">
        <div class="mx-auto max-w-2xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Cotizador</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">¿Cuánto cuesta tu envío?</h2>
            <p class="mt-2 text-sm text-muted">Origen, destino y peso -- el precio real, calculado con nuestras tarifas vigentes.</p>
            <livewire:stage-web.cotizador-widget />
        </div>
    </section>

    <section id="sucursales" class="bg-[#f2f7fa] px-6 py-16">
        <div class="mx-auto max-w-5xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Sucursales</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">Siempre cerca de ti</h2>

            @if ($sucursales->isEmpty())
                <p class="mt-6 rounded-lg border border-line bg-white px-4 py-6 text-center text-sm text-muted">
                    Todavía no hay sucursales publicadas.
                </p>
            @else
                <div class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($sucursales as $sucursal)
                        <article class="rounded-xl border border-line bg-white p-5 shadow-sm">
                            <h3 class="font-bold text-ink">{{ $sucursal->name }}</h3>
                            <p class="mt-1 flex items-center gap-1.5 text-sm text-muted">
                                <span class="material-symbols-rounded icon text-[16px]">location_on</span>
                                {{ $sucursal->address ?? $sucursal->city }}
                            </p>
                        </article>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
</x-layouts.stageweb>
