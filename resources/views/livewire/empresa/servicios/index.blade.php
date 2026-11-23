<div>
    <div class="mb-6 flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-ink">Servicios</h1>
            <p class="mt-1 text-sm text-muted">Lo que ofrecés a tus clientes. Cada servicio necesita un tarifario para cotizar.</p>
        </div>
        <button wire:click="nuevo" class="inline-flex items-center gap-1.5 rounded-lg bg-web-blue px-4 py-2.5 text-sm font-bold text-white hover:opacity-90">
            <span class="material-symbols-rounded icon text-[18px]">add</span> Nuevo servicio
        </button>
    </div>

    <div class="overflow-x-auto rounded-xl border border-line bg-white">
        <table class="min-w-full divide-y divide-line text-sm">
            <thead class="bg-[#f7fafc] text-left text-xs font-semibold uppercase text-muted">
                <tr>
                    <th class="px-4 py-3">Código</th>
                    <th class="px-4 py-3">Nombre</th>
                    <th class="px-4 py-3">Ámbito</th>
                    <th class="px-4 py-3">Horas</th>
                    <th class="px-4 py-3">Seguro</th>
                    <th class="px-4 py-3">Visible al cliente</th>
                    <th class="px-4 py-3">Tarifarios</th>
                    <th class="px-4 py-3">Activo</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @forelse ($servicios as $s)
                    <tr wire:key="servicio-{{ $s->id }}" @class(['text-muted' => ! $s->activo])>
                        <td class="px-4 py-3 font-mono font-semibold">{{ $s->codigo }}</td>
                        <td class="px-4 py-3 font-medium text-ink">{{ $s->nombre }}</td>
                        <td class="px-4 py-3">{{ ucfirst(strtolower($s->ambito)) }}</td>
                        <td class="px-4 py-3">{{ $s->horas_compromiso ? $s->horas_compromiso.' h' : '—' }}</td>
                        <td class="px-4 py-3">{{ $s->admite_seguro ? 'Sí' : 'No' }}</td>
                        <td class="px-4 py-3">{{ $s->visible_cliente ? 'Sí' : 'No' }}</td>
                        <td class="px-4 py-3">
                            @if ($s->tarifarios_count)
                                {{ $s->tarifarios_count }}
                            @else
                                <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">sin tarifario</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <button wire:click="alternarActivo({{ $s->id }})" role="switch" aria-checked="{{ $s->activo ? 'true' : 'false' }}"
                                title="{{ $s->activo ? 'Desactivar' : 'Activar' }}"
                                @class(['relative inline-flex h-5 w-9 items-center rounded-full transition', 'bg-brand-green' => $s->activo, 'bg-gray-300' => ! $s->activo])>
                                <span @class(['inline-block h-4 w-4 rounded-full bg-white shadow transition', 'translate-x-4' => $s->activo, 'translate-x-0.5' => ! $s->activo])></span>
                            </button>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <button wire:click="editar({{ $s->id }})" class="font-semibold text-web-blue hover:underline">Editar</button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-10 text-center text-muted">
                            Todavía no cargaste ningún servicio.
                            <button wire:click="nuevo" class="font-semibold text-web-blue hover:underline">Crear el primero</button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($editandoId !== null)
        <div class="fixed inset-0 z-40 bg-black/20" wire:click="cerrar"></div>
        <aside class="fixed inset-y-0 right-0 z-50 flex w-full max-w-[480px] flex-col bg-white shadow-xl">
            <div class="flex items-center justify-between border-b border-line px-6 py-4">
                <div>
                    <h2 class="text-lg font-bold text-ink">{{ $editandoId ? 'Editar servicio' : 'Nuevo servicio' }}</h2>
                    @if ($editando)
                        <x-empresa.ultimo-cambio :modelo="$editando" class="mt-0.5" />
                    @endif
                </div>
                <button wire:click="cerrar" class="text-muted hover:text-ink" aria-label="Cerrar">
                    <span class="material-symbols-rounded icon">close</span>
                </button>
            </div>

            <form wire:submit="guardar" class="flex min-h-0 flex-1 flex-col">
                <div class="flex-1 space-y-6 overflow-y-auto px-6 py-5">
                    @php
                        $input = 'mt-1 block w-full rounded-lg border border-line px-3 py-2 text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue';
                        $error = fn ($campo) => $errors->first('form.'.$campo);
                    @endphp

                    <section>
                        <h3 class="mb-3 text-xs font-extrabold uppercase tracking-widest text-muted">General</h3>
                        <div class="grid grid-cols-3 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-muted" for="codigo">Código</label>
                                <input wire:model="form.codigo" id="codigo" type="text" maxlength="10" placeholder="EXP" class="{{ $input }} font-mono uppercase">
                            </div>
                            <div class="col-span-2">
                                <label class="block text-xs font-semibold text-muted" for="nombre">Nombre</label>
                                <input wire:model="form.nombre" id="nombre" type="text" maxlength="80" placeholder="Express nacional" class="{{ $input }}">
                            </div>
                        </div>
                        @foreach (['codigo', 'nombre'] as $c) @if ($error($c)) <p class="mt-1 text-xs text-brand-red">{{ $error($c) }}</p> @endif @endforeach

                        <div class="mt-3 grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-muted" for="ambito">Ámbito</label>
                                <select wire:model="form.ambito" id="ambito" class="{{ $input }}">
                                    <option value="LOCAL">Local</option>
                                    <option value="NACIONAL">Nacional</option>
                                    <option value="AEREO">Aéreo</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-muted" for="tipo_carga">Tipo de carga</label>
                                <select wire:model="form.tipo_carga" id="tipo_carga" class="{{ $input }}">
                                    <option value="">Cualquiera</option>
                                    @foreach ($tiposCarga as $t)
                                        <option value="{{ $t->codigo }}">{{ $t->descripcion }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-muted" for="horas">Horas comprometidas</label>
                                <input wire:model="form.horas_compromiso" id="horas" type="number" min="1" placeholder="24" class="{{ $input }}">
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-muted" for="factor">Factor volumétrico</label>
                                <input wire:model="form.factor_volumetrico" id="factor" type="number" step="0.01" min="1" class="{{ $input }}">
                            </div>
                        </div>
                        <p class="mt-1 text-xs text-muted">Peso volumétrico = largo × ancho × alto (cm) ÷ factor. Se cobra el mayor entre real y volumétrico.</p>
                        @foreach (['ambito', 'tipo_carga', 'horas_compromiso', 'factor_volumetrico'] as $c) @if ($error($c)) <p class="mt-1 text-xs text-brand-red">{{ $error($c) }}</p> @endif @endforeach
                    </section>

                    @php
                        $secciones = [
                            'Seguro' => [['admite_seguro', 'Admite seguro opcional', 'El cliente decide si asegura. Las tasas se configuran por categoría.']],
                            'Reglas' => [
                                ['exige_foto_recojo', 'Exige foto en el recojo', null],
                                ['exige_doc_entrega', 'Exige CI en la entrega', null],
                                ['permite_ventana_entrega', 'Permite elegir horario de entrega', null],
                            ],
                            'Autogestión del destinatario' => [
                                ['permite_cambio_fecha', 'Permite cambiar la fecha', null],
                                ['permite_cambio_lugar', 'Permite cambiar el lugar', null],
                                ['cambio_lugar_requiere_aprobacion', 'El cambio de lugar requiere aprobación del remitente', null],
                                ['permite_autorizado', 'Permite que reciba un autorizado', null],
                            ],
                            'Publicación' => [
                                ['visible_cliente', 'Visible para clientes', 'Aparece en tu sitio público y en el cotizador.'],
                                ['activo', 'Activo', null],
                            ],
                        ];
                    @endphp

                    @foreach ($secciones as $titulo => $campos)
                        <section>
                            <h3 class="mb-2 text-xs font-extrabold uppercase tracking-widest text-muted">{{ $titulo }}</h3>
                            <div class="space-y-2">
                                @foreach ($campos as [$campo, $etiqueta, $ayuda])
                                    <label class="flex items-start gap-2.5 text-sm text-ink">
                                        <input wire:model="form.{{ $campo }}" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-line text-web-blue focus:ring-web-blue">
                                        <span>{{ $etiqueta }}@if ($ayuda)<span class="block text-xs text-muted">{{ $ayuda }}</span>@endif</span>
                                    </label>
                                @endforeach
                                @if ($titulo === 'Autogestión del destinatario')
                                    <div class="flex items-center gap-2 pt-1 text-sm">
                                        <label for="max_dias" class="text-ink">Máximo de días para reprogramar</label>
                                        <input wire:model="form.max_dias_reprogramar" id="max_dias" type="number" min="0" max="60"
                                            class="w-20 rounded-lg border border-line px-2 py-1 text-sm focus:border-web-blue focus:outline-none">
                                    </div>
                                    @if ($error('max_dias_reprogramar')) <p class="text-xs text-brand-red">{{ $error('max_dias_reprogramar') }}</p> @endif
                                @endif
                            </div>
                        </section>
                    @endforeach
                </div>

                <div class="flex justify-end gap-2 border-t border-line px-6 py-4">
                    <button type="button" wire:click="cerrar" class="rounded-lg px-4 py-2 text-sm font-semibold text-muted hover:bg-[#f2f7fa]">Cancelar</button>
                    <button type="submit" class="rounded-lg bg-web-blue px-5 py-2 text-sm font-bold text-white hover:opacity-90">Guardar</button>
                </div>
            </form>
        </aside>
    @endif
</div>
