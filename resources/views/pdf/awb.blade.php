<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>AWB {{ $awb }}</title>
<style>
    @page { margin: 26pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; }
    .awb { font-family: DejaVu Sans Mono, monospace; font-size: 20pt; font-weight: bold; }
    .rot { font-size: 7pt; color: #555; text-transform: uppercase; }
    table { width: 100%; border-collapse: collapse; margin-top: 6pt; }
    td, th { border: 1px solid #999; padding: 4pt; vertical-align: top; text-align: left; }
    th { background: #eee; font-size: 8pt; }
    .num { text-align: right; }
    .firmas td { border: none; padding-top: 34pt; width: 50%; }
    .linea { border-top: 1px solid #000; padding-top: 2pt; }
</style>
</head>
<body>
    {{-- AIR-01: guía aérea doméstica (AWB). --}}
    <div class="rot">Guía aérea (AWB) doméstica</div>
    <div class="awb">{{ $awb }}</div>
    <table>
        <tr>
            <td><span class="rot">Aeropuerto de origen</span><br>{{ $g->sucursalOrigen?->name }} ({{ $g->ciudadOrigen?->nombre }})</td>
            <td><span class="rot">Aeropuerto de destino</span><br>{{ $g->sucursalDestino?->name }} ({{ $g->ciudadDestino?->nombre }})</td>
            <td><span class="rot">Fecha de aceptación</span><br>{{ substr((string) $g->getRawOriginal('created_at'), 0, 16) }}</td>
        </tr>
        <tr>
            <td><span class="rot">Expedidor</span><br>{{ $g->cliente?->razon_social ?: $g->cliente?->nombre }}<br>{{ $g->cliente?->nit ?: $g->cliente?->nro_documento }}</td>
            <td colspan="2"><span class="rot">Consignatario</span><br>{{ $g->destinatario['nombre'] ?? '' }} · CI/NIT {{ $g->destinatario['documento'] ?? '' }} · {{ $g->destinatario['telefono'] ?? '' }}</td>
        </tr>
        <tr>
            <td><span class="rot">Tipo de carga</span><br>{{ $carga }}</td>
            <td><span class="rot">Naturaleza y cantidad</span><br>{{ $g->descripcion }}</td>
            <td><span class="rot">Manejo</span><br>{{ collect($g->instrucciones_manejo ?? [])->map(fn ($i) => $instrucciones[$i] ?? $i)->implode(', ') ?: '—' }}</td>
        </tr>
    </table>
    <table>
        <tr><th>Pieza</th><th class="num">Peso (kg)</th><th class="num">Medidas (cm)</th></tr>
        @foreach ($g->piezas->sortBy('nro_pieza') as $p)
        <tr><td>{{ $p->codigo }}</td><td class="num">{{ $p->peso_kg }}</td><td class="num">{{ $p->largo_cm ? "{$p->largo_cm} × {$p->ancho_cm} × {$p->alto_cm}" : '—' }}</td></tr>
        @endforeach
    </table>
    <table>
        <tr><th>Piezas</th><th>Peso real</th><th>Volumétrico</th><th>Tarifable</th><th>Servicio</th><th>Pago</th><th class="num">Importe (Bs)</th></tr>
        <tr><td>{{ $g->total_piezas }}</td><td>{{ $g->peso_real_kg }} kg</td><td>{{ $g->peso_volumetrico_kg ?? '—' }} kg</td><td>{{ $g->peso_tarifable_kg }} kg</td>
            <td>{{ $g->servicio?->nombre }}</td><td>{{ $g->modalidad_pago }}</td><td class="num">{{ number_format((float) $g->importe_total, 2) }}</td></tr>
    </table>
    <table class="firmas">
        <tr><td><div class="linea">Firma del expedidor</div></td><td><div class="linea">Firma del agente de carga</div></td></tr>
    </table>
</body>
</html>
