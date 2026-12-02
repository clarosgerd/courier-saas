<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Minidespacho {{ $m['codigo'] }}</title>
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
    {{-- LOG-18: minidespacho de reparto (formato carta de la sección 2.7). --}}
    <div class="rot">Minidespacho de {{ $m['tipo'] === 'REPARTO' ? 'reparto' : 'recolección' }} · {{ $empresa }}</div>
    <h1 class="mono">{{ $m['codigo'] }}</h1>
    <table>
        <tr>
            <td><span class="rot">Mensajero</span><br>{{ $m['mensajero'] }}</td>
            <td><span class="rot">Vehículo</span><br>{{ $m['vehiculo'] ?? '—' }}</td>
            <td><span class="rot">Zona</span><br>{{ $m['zona'] ?? '—' }}</td>
            <td><span class="rot">Fecha</span><br>{{ $m['fecha'] }}</td>
        </tr>
    </table>
    <table>
        <tr><th>#</th><th>Guía</th><th>Destinatario</th><th>Piezas</th><th class="num">Peso (kg)</th><th class="num">A cobrar (Bs)</th></tr>
        @foreach ($paradas as $numero => $piezas)
            @php($g = $piezas->first())
            <tr>
                <td>{{ $g->orden ?? '—' }}</td>
                <td class="mono">{{ $numero }}</td>
                <td>{{ json_decode($g->destinatario, true)['nombre'] ?? '' }}</td>
                <td class="mono">{{ $piezas->pluck('codigo')->implode(', ') }}</td>
                <td class="num">{{ number_format($piezas->sum('peso_kg'), 2, ',', '.') }}</td>
                <td class="num">{{ $g->modalidad_pago === 'COLLECT' ? number_format($g->importe_total, 2, ',', '.') : ($g->modalidad_pago === 'COD' ? number_format($g->monto_cod, 2, ',', '.') : '—') }}</td>
            </tr>
        @endforeach
        <tr><th colspan="3">Totales: {{ $m['paradas'] }} paradas</th><th>{{ $m['piezas'] }} piezas</th><th class="num">{{ number_format($m['peso_kg'], 2, ',', '.') }}</th><th></th></tr>
    </table>
    <table class="firmas">
        <tr><td><div class="linea">Entrega (oficina)</div></td><td><div class="linea">Recibe (mensajero)</div></td></tr>
    </table>
</body>
</html>
