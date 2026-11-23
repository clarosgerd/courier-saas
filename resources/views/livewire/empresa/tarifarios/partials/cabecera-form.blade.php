@php
    $input = 'mt-1 block w-full rounded-lg border border-line px-3 py-2 text-sm focus:border-web-blue focus:outline-none focus:ring-1 focus:ring-web-blue';
@endphp
<div class="space-y-4">
    <div>
        <label for="t_nombre" class="block text-xs font-semibold text-muted">Nombre</label>
        <input wire:model="form.nombre" id="t_nombre" type="text" maxlength="80" placeholder="General 2027" class="{{ $input }}">
        @error('form.nombre') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
    </div>
    <div>
        <label for="t_servicio" class="block text-xs font-semibold text-muted">Servicio</label>
        <select wire:model="form.servicio_id" id="t_servicio" class="{{ $input }}">
            <option value="">Elegí un servicio</option>
            @foreach ($servicios as $s)
                <option value="{{ $s->id }}">{{ $s->nombre }} ({{ $s->codigo }})</option>
            @endforeach
        </select>
        @error('form.servicio_id') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
    </div>
    @if ($tiposCliente->isNotEmpty())
        <div>
            <label for="t_tipo" class="block text-xs font-semibold text-muted">Tipo de cliente</label>
            <select wire:model="form.tipo_cliente_id" id="t_tipo" class="{{ $input }}">
                <option value="">General (todos los clientes)</option>
                @foreach ($tiposCliente as $tc)
                    <option value="{{ $tc->id }}">{{ $tc->descripcion }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div>
        <span class="block text-xs font-semibold text-muted">Método</span>
        @if ($metodoBloqueado)
            <p class="mt-1 text-sm text-ink">{{ $form['metodo'] === 'MATRIZ' ? 'Matriz' : 'Distancia' }}
                <span class="text-xs text-muted">-- no se puede cambiar con precios ya cargados</span></p>
        @else
            <div class="mt-1 grid grid-cols-2 gap-2">
                @foreach (['MATRIZ' => ['Matriz', 'Precio por ruta (origen → destino) y peso.'], 'DISTANCIA' => ['Distancia', 'Precio por km recorrido y peso.']] as $valor => [$etiqueta, $ayuda])
                    <label @class(['cursor-pointer rounded-lg border p-3 text-sm', 'border-web-blue bg-[#e8f0f8]' => ($form['metodo'] ?? '') === $valor, 'border-line' => ($form['metodo'] ?? '') !== $valor])>
                        <input wire:model.live="form.metodo" type="radio" value="{{ $valor }}" class="sr-only">
                        <span class="font-semibold text-ink">{{ $etiqueta }}</span>
                        <span class="block text-xs text-muted">{{ $ayuda }}</span>
                    </label>
                @endforeach
            </div>
        @endif
        @error('form.metodo') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
    </div>
    <div class="grid grid-cols-2 gap-3">
        <div>
            <label for="t_desde" class="block text-xs font-semibold text-muted">Vigente desde</label>
            <input wire:model="form.vigente_desde" id="t_desde" type="date" class="{{ $input }}">
            @error('form.vigente_desde') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="t_hasta" class="block text-xs font-semibold text-muted">Vigente hasta <span class="font-normal">(opcional)</span></label>
            <input wire:model="form.vigente_hasta" id="t_hasta" type="date" class="{{ $input }}">
            @error('form.vigente_hasta') <p class="mt-1 text-xs text-brand-red">{{ $message }}</p> @enderror
        </div>
    </div>
    <label class="flex items-center gap-2.5 text-sm text-ink">
        <input wire:model="form.activo" type="checkbox" class="h-4 w-4 rounded border-line text-web-blue focus:ring-web-blue"> Activo
    </label>
</div>
