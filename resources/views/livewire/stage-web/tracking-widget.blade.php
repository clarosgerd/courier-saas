<div class="mt-6">
    <form wire:submit="rastrear" class="flex gap-2">
        <div class="flex h-14 flex-1 items-center gap-2 rounded-lg border border-line bg-white px-4">
            <span class="material-symbols-rounded icon text-web-blue">qr_code_scanner</span>
            <input wire:model="numero" type="text" placeholder="Ej. 123 o EMP-00000123-1/2"
                class="w-full border-0 bg-transparent text-sm focus:outline-none focus:ring-0">
        </div>
        <button type="submit" class="rounded-lg bg-web-blue px-6 text-sm font-bold text-white hover:opacity-90">
            Rastrear envío
        </button>
    </form>

    @if ($error)
        <p class="mt-4 rounded bg-red-50 px-3 py-2 text-sm text-brand-red">{{ $error }}</p>
    @endif

    @if ($resultado)
        <div class="mt-4 rounded-xl border border-line bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <small class="text-xs text-muted">{{ $resultado['pieza_codigo'] ?? 'ENVÍO' }}</small>
                    <p class="font-mono font-bold text-ink">{{ $resultado['pieza_codigo'] ?? $resultado['numero'] }}</p>
                </div>
                <span class="rounded-full bg-primary-50 px-3 py-1 text-xs font-bold text-primary">{{ $resultado['estado'] }}</span>
            </div>
            <p class="mt-3 text-sm text-muted">{{ $resultado['origin_city'] }} → {{ $resultado['destination_city'] }}</p>
            @if ($resultado['recipient_name'])
                <p class="text-sm text-muted">Para: {{ $resultado['recipient_name'] }}</p>
            @endif

            @if (! empty($resultado['piezas']) && $resultado['piezas']->isNotEmpty())
                <div class="mt-4 space-y-1 border-t border-line pt-3">
                    @foreach ($resultado['piezas'] as $pieza)
                        <div class="flex items-center justify-between text-sm">
                            <span class="font-mono text-muted">{{ $pieza['codigo'] }}</span>
                            <span class="font-semibold text-ink">{{ $pieza['estado'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($resultado['events']->isNotEmpty())
                <div class="mt-4 space-y-2 border-t border-line pt-3">
                    @foreach ($resultado['events'] as $evento)
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-ink">{{ $evento['estado'] }}</span>
                            <span class="text-muted">{{ \Illuminate\Support\Carbon::parse($evento['ocurrido_en'])->format('d/m H:i') }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
