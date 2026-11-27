<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Despacho {{ $d->numero }}</title>
<style>
    @page { margin: 26pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; }
    h1 { font-size: 16pt; margin: 0; }
    h2 { font-size: 12pt; margin: 10pt 0 4pt; }
    .rot { font-size: 7pt; color: #555; text-transform: uppercase; }
    table { width: 100%; border-collapse: collapse; margin-top: 4pt; }
    th, td { border: 1px solid #999; padding: 3pt 4pt; text-align: left; }
    th { background: #eee; font-size: 8pt; }
    .num { text-align: right; }
    .firmas td { border: none; padding-top: 30pt; width: 50%; vertical-align: bottom; }
    .linea { border-top: 1px solid #000; padding-top: 2pt; }
    .salto { page-break-after: always; }
</style>
</head>
<body>
@foreach ($manifiestos as $m)
    {{-- LOG-09: un manifiesto por destino final, con contenedores, piezas sueltas, totales y firmas. --}}
    <div class="rot">Despacho</div>
    <h1>Despacho {{ $d->numero }} · {{ $d->sucursalOrigen?->abreviatura }} → {{ $d->sucursalDestino?->abreviatura }}</h1>
    <table>
        <tr>
            <td><span class="rot">Transportista</span><br>{{ $d->transportista?->nombre }}</td>
            <td><span class="rot">Vehículo / guía del transportista</span><br>{{ $d->vehiculo?->placa ?? '—' }} / {{ $d->guia_transportista ?? '—' }}</td>
            <td><span class="rot">Salida</span><br>{{ substr((string) $d->getRawOriginal('salida_en'), 0, 16) }}</td>
        </tr>
    </table>

    <h2>Manifiesto {{ $m['numero'] }} · destino final {{ $m['destino']['abreviatura'] ?? '' }}@if ($m['transbordo']) (transbordo)@endif</h2>
    @if ($m['contenedores'])
    <table>
        <tr><th>Contenedor</th><th>Tipo</th><th>Precinto</th><th class="num">Piezas</th><th class="num">Peso (kg)</th></tr>
        @foreach ($m['contenedores'] as $c)
        <tr><td>{{ $c['codigo'] }}</td><td>{{ $c['tipo'] }}</td><td>{{ $c['precinto'] ?? '—' }}</td><td class="num">{{ $c['piezas'] }}</td><td class="num">{{ $c['peso_kg'] ?? '—' }}</td></tr>
        @endforeach
    </table>
    @endif
    @if ($m['piezas_sueltas'])
    <table>
        <tr><th>Pieza suelta</th><th>Guía</th><th class="num">Peso (kg)</th></tr>
        @foreach ($m['piezas_sueltas'] as $p)
        <tr><td>{{ $p['codigo'] }}</td><td>{{ $p['guia'] }}</td><td class="num">{{ $p['peso_kg'] ?? '—' }}</td></tr>
        @endforeach
    </table>
    @endif
    <table>
        <tr><th>Contenedores</th><th>Piezas</th><th>Peso total (kg)</th></tr>
        <tr><td>{{ count($m['contenedores']) }}</td><td>{{ $m['total_piezas'] }}</td><td>{{ $m['peso_kg'] }}</td></tr>
    </table>

    <table class="firmas">
        <tr>
            <td><div class="linea">Entrega (courier)</div></td>
            <td>
                @if ($firmas[$m['id']] ?? null)<img src="{{ $firmas[$m['id']] }}" height="50"><br>@endif
                <div class="linea">Recibe (transportista){{ $m['entregado_a'] ? ': '.$m['entregado_a'] : '' }}</div>
            </td>
        </tr>
    </table>
    @if (! $loop->last)<div class="salto"></div>@endif
@endforeach
</body>
</html>
