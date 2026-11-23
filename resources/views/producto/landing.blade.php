<x-layouts.producto>
    <section class="px-6 py-20 text-white sm:py-28" style="background: linear-gradient(120deg, var(--color-web-navy) 0%, var(--color-primary) 100%);">
        <div class="mx-auto max-w-3xl text-center">
            <span class="inline-flex items-center gap-2 text-xs font-extrabold uppercase tracking-widest text-[#b9d8eb]">
                <span class="h-1.5 w-1.5 rounded-full bg-[#55d581]"></span> Software para empresas courier
            </span>
            <h1 class="mt-4 text-4xl font-extrabold leading-tight tracking-tight sm:text-5xl">
                Tu courier, con <span class="text-accent">su propio sitio</span> desde el primer día.
            </h1>
            <p class="mx-auto mt-5 max-w-xl text-base text-[#c8ddea]">
                Guías, piezas, tarifas, tracking público y cotizador en línea para tus clientes --
                cada empresa con su subdominio y su base de datos aparte.
            </p>
            <div class="mt-8 flex flex-wrap justify-center gap-3">
                <a href="{{ route('producto.registro') }}" class="inline-flex h-[50px] items-center gap-2 rounded-lg bg-accent px-6 font-extrabold text-white hover:opacity-90">
                    Registrar mi empresa
                    <span class="material-symbols-rounded icon text-[18px]">arrow_forward</span>
                </a>
                <a href="#como-funciona" class="inline-flex h-[50px] items-center rounded-lg border border-white/40 bg-white/5 px-6 font-extrabold text-white hover:bg-white/10">
                    Cómo funciona
                </a>
            </div>
        </div>
    </section>

    <section id="modulos" class="px-6 py-16">
        <div class="mx-auto max-w-5xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Qué incluye</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">Lo que tu empresa tiene al darse de alta</h2>
            <div class="mt-8 grid gap-4 sm:grid-cols-3">
                @foreach ([
                    ['language', 'Sitio público propio', 'tuempresa.'.parse_url(config('app.url'), PHP_URL_HOST).' con tus servicios y sucursales.'],
                    ['location_searching', 'Tracking sin login', 'Tus clientes rastrean su envío con el número de guía o de pieza.'],
                    ['calculate', 'Cotizador en línea', 'Precios reales calculados con tus propias tarifas por ruta y peso.'],
                ] as [$icono, $titulo, $texto])
                    <div class="rounded-xl border border-line bg-white p-5">
                        <span class="material-symbols-rounded icon text-[28px] text-primary">{{ $icono }}</span>
                        <h3 class="mt-3 font-bold text-ink">{{ $titulo }}</h3>
                        <p class="mt-1 text-sm text-muted">{{ $texto }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    @php($planes = \App\Models\Plan::ofrecidos()->get())
    @if ($planes->isNotEmpty())
        <section id="planes" class="px-6 py-16">
            <div class="mx-auto max-w-5xl">
                <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Planes</span>
                <h2 class="mt-2 text-2xl font-bold text-ink">Elegí el plan que va con tu volumen</h2>
                <p class="mt-1 text-sm text-muted">Registrarse no tiene costo: el plan se confirma al aprobar tu alta.</p>
                <div class="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($planes as $plan)
                        <div class="flex flex-col rounded-xl border border-line bg-white p-6">
                            <h3 class="text-lg font-bold text-ink">{{ $plan->name }}</h3>
                            @if ($plan->descripcion) <p class="mt-1 text-sm text-muted">{{ $plan->descripcion }}</p> @endif
                            <div class="mt-4">
                                <span class="text-3xl font-extrabold text-ink">Bs {{ number_format((float) $plan->monthly_price, 0, ',', '.') }}</span>
                                <span class="text-sm text-muted">/mes</span>
                            </div>
                            <p class="mt-1 text-sm text-muted">
                                {{ number_format($plan->included_shipments, 0, ',', '.') }} guías/mes incluidas ·
                                Bs {{ number_format((float) $plan->extra_shipment_price, 2, ',', '.') }} por guía extra
                            </p>
                            @if ($plan->caracteristicas())
                                <ul class="mt-4 flex-1 space-y-1.5 text-sm text-ink">
                                    @foreach ($plan->caracteristicas() as $caracteristica)
                                        <li class="flex gap-2"><span class="material-symbols-rounded icon text-[18px] text-brand-green">check</span>{{ $caracteristica }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            <a href="{{ route('producto.registro', ['plan' => $plan->id]) }}"
                                class="mt-6 inline-flex h-11 items-center justify-center rounded-lg bg-primary px-5 text-sm font-bold text-white hover:bg-primary-dark">
                                Empezar con {{ $plan->name }}
                            </a>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section id="como-funciona" class="bg-[#f2f7fa] px-6 py-16">
        <div class="mx-auto max-w-5xl">
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Cómo funciona</span>
            <h2 class="mt-2 text-2xl font-bold text-ink">Tres pasos para empezar</h2>
            <ol class="mt-8 grid gap-4 sm:grid-cols-3">
                @foreach ([
                    ['Enviás la solicitud', 'Nombre de tu empresa, el subdominio que querés y un contacto.'],
                    ['La revisamos', 'Nuestro equipo aprueba el alta y crea tu espacio.'],
                    ['Recibís tu acceso', 'Te contactamos con el usuario administrador de tu empresa.'],
                ] as $i => [$titulo, $texto])
                    <li class="rounded-xl border border-line bg-white p-5">
                        <span class="grid h-8 w-8 place-items-center rounded-full bg-primary text-sm font-extrabold text-white">{{ $i + 1 }}</span>
                        <h3 class="mt-3 font-bold text-ink">{{ $titulo }}</h3>
                        <p class="mt-1 text-sm text-muted">{{ $texto }}</p>
                    </li>
                @endforeach
            </ol>
            <div class="mt-10 text-center">
                <a href="{{ route('producto.registro') }}" class="inline-flex h-[50px] items-center rounded-lg bg-primary px-6 font-extrabold text-white hover:bg-primary-dark">
                    Registrar mi empresa
                </a>
            </div>
        </div>
    </section>
</x-layouts.producto>
