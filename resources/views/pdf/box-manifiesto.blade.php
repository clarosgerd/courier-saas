<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Manifiesto {{ $e['codigo'] }}</title>
<style>
    @page { margin: 26pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #111; }
    h1 { font-size: 15pt; margin: 0; }
    .rot { font-size: 7pt; color: #555; text-transform: uppercase; }
    table { width: 100%; border-collapse: collapse; margin-top: 6pt; }
    td, th { border: 1px solid #999; padding: 3pt 4pt; vertical-align: top; text-align: left; }
    th { background: #eee; font-size: 7.5pt; }
    .num { text-align: right; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
    .firmas td { border: none; padding-top: 34pt; width: 50%; }
    .linea { border-top: 1px solid #000; padding-top: 2pt; }
</style>
</head>
<body>
    {{-- StageBOX: manifiesto del embarque internacional (Miami → Bolivia). --}}
    <div class="rot">Manifiesto de embarque · {{ $empresa }}</div>
    <h1 class="mono">{{ $e['codigo'] }}</h1>
    <table>
        <tr>
            <td><span class="rot">Modalidad</span><br>{{ ['AEREO' => 'Carga aérea', 'MARITIMO' => 'Marítimo', 'EQUIPAJE' => 'Equipaje'][$e['modalidad']] }}</td>
            <td><span class="rot">Origen → destino</span><br>{{ $e['origen'] }} → {{ $e['destino'] }}</td>
            <td><span class="rot">Agencia despachante</span><br>{{ $e['agencia_despachante'] ?? '—' }}</td>
            <td><span class="rot">Guía del transporte</span><br>{{ $e['guia_transporte'] ?? '—' }}</td>
        </tr>
    </table>
    <table>
        <tr><th>Paquete</th><th>Casillero</th><th>Consignatario</th><th>Contenido</th><th class="num">Valor (USD)</th><th class="num">Peso (kg)</th></tr>
        @forelse ($e['detalle_paquetes'] as $p)
            <tr>
                <td class="mono">{{ $p['codigo'] }}</td><td class="mono">{{ $p['casillero'] }}</td><td>{{ $p['cliente'] }}</td><td>{{ $p['contenido'] ?? '—' }}</td>
                <td class="num">{{ $p['valor_usd'] !== null ? number_format($p['valor_usd'], 2) : '—' }}</td><td class="num">{{ number_format($p['peso_kg'], 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="6">Sin paquetes.</td></tr>
        @endforelse
        <tr>
            <th colspan="4">Totales: {{ $e['paquetes'] }} paquetes</th>
            <th class="num">{{ number_format(collect($e['detalle_paquetes'])->sum('valor_usd'), 2) }}</th><th class="num">{{ number_format($e['peso_kg'], 2) }}</th>
        </tr>
    </table>
    <table class="firmas">
        <tr>
            <td><div class="linea">Warehouse · nombre y firma</div></td>
            <td><div class="linea">Agencia despachante / transportista · nombre y firma</div></td>
        </tr>
    </table>
</body>
</html>
