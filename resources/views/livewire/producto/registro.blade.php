<section class="bg-[#f2f7fa] px-6 py-16">
    <div class="mx-auto max-w-2xl">
        @if ($enviada)
            <div class="rounded-xl border border-line bg-white p-8 text-center shadow-sm">
                <span class="material-symbols-rounded icon text-[44px] text-brand-green">check_circle</span>
                <h1 class="mt-3 text-2xl font-bold text-ink">¡Recibimos tu solicitud!</h1>
                <p class="mt-2 text-sm text-muted">
                    La revisamos y te escribimos a <strong class="text-ink">{{ $email }}</strong> con el acceso
                    de administrador de tu empresa.
                </p>
                <a href="{{ route('producto.landing') }}" class="mt-6 inline-block text-sm font-bold text-primary hover:underline">Volver al inicio</a>
            </div>
        @else
            <span class="text-xs font-extrabold uppercase tracking-widest text-muted">Registro</span>
            <h1 class="mt-2 text-2xl font-bold text-ink">Registrá tu empresa courier</h1>
            <p class="mt-2 text-sm text-muted">Completá los datos y revisamos tu solicitud. No se cobra nada por registrarse.</p>

            <form wire:submit="enviar" class="mt-6 space-y-5 rounded-xl border border-line bg-white p-6 shadow-sm">
                <div>
                    <label for="nombreEmpresa" class="block text-xs font-semibold text-muted">Nombre de la empresa</label>
                    <input wire:model.live.debounce.400ms="nombreEmpresa" id="nombreEmpresa" type="text" placeholder="Courier Andino S.R.L."
                        class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                    @error('nombreEmpresa') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="slug" class="block text-xs font-semibold text-muted">Subdominio de tu sitio</label>
                    <div class="mt-1 flex items-stretch overflow-hidden rounded-lg border border-line focus-within:border-primary focus-within:ring-1 focus-within:ring-primary">
                        <input wire:model.blur="slug" id="slug" type="text" placeholder="courier-andino"
                            class="block w-full border-0 px-3 py-2.5 text-sm focus:outline-none focus:ring-0">
                        <span class="flex shrink-0 items-center whitespace-nowrap border-l border-line bg-app-bg px-3 text-sm text-muted">.{{ $dominioCentral }}</span>
                    </div>
                    <p class="mt-1 text-xs text-muted">Minúsculas, números y guiones. Es la dirección del sitio público de tu empresa.</p>
                    @error('slug') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <label for="contactoNombre" class="block text-xs font-semibold text-muted">Tu nombre</label>
                        <input wire:model="contactoNombre" id="contactoNombre" type="text"
                            class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                        @error('contactoNombre') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="email" class="block text-xs font-semibold text-muted">Correo</label>
                        <input wire:model="email" id="email" type="email"
                            class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                        @error('email') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="telefono" class="block text-xs font-semibold text-muted">Teléfono <span class="font-normal">(opcional)</span></label>
                        <input wire:model="telefono" id="telefono" type="tel"
                            class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                        @error('telefono') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="ciudad" class="block text-xs font-semibold text-muted">Ciudad <span class="font-normal">(opcional)</span></label>
                        <input wire:model="ciudad" id="ciudad" type="text"
                            class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                        @error('ciudad') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </div>
                </div>

                @if ($planes->isNotEmpty())
                    <fieldset>
                        <legend class="block text-xs font-semibold text-muted">Plan que te interesa <span class="font-normal">(opcional, lo confirmamos al aprobar)</span></legend>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($planes as $plan)
                                <button type="button" wire:key="plan-{{ $plan->id }}" wire:click="$set('planId', {{ $plan->id }})" @class([
                                    'flex flex-col rounded-lg border px-3 py-2.5 text-left text-sm',
                                    'border-primary bg-primary/5 ring-1 ring-primary' => $planId === $plan->id,
                                    'border-line hover:border-primary/50' => $planId !== $plan->id,
                                ])>
                                    <span class="font-bold text-ink">{{ $plan->name }} · Bs {{ number_format((float) $plan->monthly_price, 0, ',', '.') }}/mes</span>
                                    <span class="text-xs text-muted">{{ number_format($plan->included_shipments, 0, ',', '.') }} guías/mes incluidas</span>
                                </button>
                            @endforeach
                            <button type="button" wire:click="$set('planId', null)" @class([
                                'flex items-center rounded-lg border px-3 py-2.5 text-left text-sm',
                                'border-primary bg-primary/5 ring-1 ring-primary' => $planId === null,
                                'border-line hover:border-primary/50' => $planId !== null,
                            ])>
                                <span class="font-bold text-ink">Todavía no sé</span>
                            </button>
                        </div>
                        @error('planId') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                    </fieldset>
                @endif

                <div>
                    <label for="mensaje" class="block text-xs font-semibold text-muted">Algo que debamos saber <span class="font-normal">(opcional)</span></label>
                    <textarea wire:model="mensaje" id="mensaje" rows="3"
                        class="mt-1 block w-full rounded-lg border border-line px-3 py-2.5 text-sm focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"></textarea>
                    @error('mensaje') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
                </div>

                {{-- Honeypot: invisible para personas, los bots lo llenan. --}}
                <div class="hidden" aria-hidden="true">
                    <label for="website">No completar</label>
                    <input wire:model="website" id="website" type="text" tabindex="-1" autocomplete="off">
                </div>

                <button type="submit" wire:loading.attr="disabled"
                    class="w-full rounded-lg bg-primary px-6 py-3 text-sm font-bold text-white hover:bg-primary-dark disabled:opacity-60">
                    <span wire:loading.remove wire:target="enviar">Enviar solicitud</span>
                    <span wire:loading wire:target="enviar">Enviando…</span>
                </button>
            </form>
        @endif
    </div>
</section>
