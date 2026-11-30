<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Manifiesto {{ $m['vuelo']['numero_vuelo'] }}</title>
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
    {{-- AIR-06: manifiesto de carga por vuelo. Horas en hora de Bolivia. --}}
    <div class="rot">Manifiesto de carga · {{ $empresa }}</div>
    <h1>Vuelo {{ $m['vuelo']['numero_vuelo'] }} · {{ $m['vuelo']['ruta'] }}</h1>
    <table>
        <tr>
            <td><span class="rot">Fecha</span><br>{{ $m['vuelo']['fecha'] }}</td>
            <td><span class="rot">Salida programada</span><br>{{ $local($m['vuelo']['salida_prog']) }}</td>
            <td><span class="rot">Matrícula</span><br>{{ $m['vuelo']['matricula'] ?? '—' }}</td>
            <td><span class="rot">Estado</span><br>{{ $m['vuelo']['estado'] }}{{ $m['vuelo']['cerrado_en'] ? ' · cerrado '.$local($m['vuelo']['cerrado_en']) : '' }}</td>
        </tr>
    </table>
    <table>
        <tr><th>AWB</th><th>Expedidor</th><th>Consignatario</th><th>Naturaleza</th><th>Orig.</th><th>Dest.</th><th class="num">Piezas</th><th class="num">Peso (kg)</th><th>ULD</th></tr>
        @forelse ($m['awb'] as $a)
            <tr>
                <td class="mono">{{ $a['awb'] }}</td><td>{{ $a['expedidor'] }}</td><td>{{ $a['consignatario'] }}</td>
                <td>{{ $a['naturaleza'] }} ({{ $a['tipo_carga'] }})</td><td>{{ $a['origen'] }}</td><td>{{ $a['destino'] }}</td>
                <td class="num">{{ $a['piezas'] }}</td><td class="num">{{ number_format($a['peso_kg'], 2) }}</td><td class="mono">{{ implode(', ', $a['uld']) }}</td>
            </tr>
        @empty
            <tr><td colspan="9">Sin carga confirmada.</td></tr>
        @endforelse
        <tr>
            <th colspan="6">Totales: {{ $m['totales']['awb'] }} AWB · {{ $m['totales']['ulds'] }} ULD</th>
            <th class="num">{{ $m['totales']['piezas'] }}</th><th class="num">{{ number_format($m['totales']['peso_kg'], 2) }}</th><th></th>
        </tr>
    </table>
    @if (count($m['ulds']))
        <table>
            <tr><th>ULD</th><th>Tipo</th><th>Precinto</th><th class="num">Peso bruto (kg)</th></tr>
            @foreach ($m['ulds'] as $u)
                <tr><td class="mono">{{ $u['codigo'] }}</td><td>{{ $u['uld_tipo'] }}</td><td>{{ $u['precinto'] ?? '—' }}</td>
                    <td class="num">{{ $u['peso_bruto_kg'] !== null ? number_format($u['peso_bruto_kg'], 2) : '—' }}</td></tr>
            @endforeach
        </table>
    @endif
    <table class="firmas">
        <tr>
            <td><div class="linea">Agente de carga · nombre y firma</div></td>
            <td><div class="linea">Tripulación o rampa · nombre y firma</div></td>
        </tr>
    </table>
</body>
</html>
