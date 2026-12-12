<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Constancia de entrega {{ $guia->numero }}</title>
<style>
    @page { margin: 26pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #111; }
    h1 { font-size: 13pt; margin: 0 0 2pt; }
    .numero { font-family: DejaVu Sans Mono, monospace; font-size: 14pt; font-weight: bold; }
    .caja { border: 1px solid #999; padding: 6pt; margin: 8pt 0; }
    .rot { font-size: 7pt; color: #555; text-transform: uppercase; }
    .ok { color: #126b2f; font-weight: bold; }
    .nota { font-size: 7pt; color: #555; }
</style>
</head>
<body>
    <div class="rot">{{ $empresa }}</div>
    <h1>Constancia de entrega</h1>
    <div class="numero">{{ $guia->numero }}</div>
    <div class="ok">Entregado el {{ $d['prueba_entrega']['hora'] ? date('d/m/Y \a \l\a\s H:i', strtotime($d['prueba_entrega']['hora'])) : '' }}</div>

    <div class="caja">
        <div class="rot">Recibió</div>
        <div>{{ $d['prueba_entrega']['recibio'] ?? '—' }} @if ($d['prueba_entrega']['documento']) · CI {{ $d['prueba_entrega']['documento'] }} @endif
            @if ($d['prueba_entrega']['parentesco']) ({{ $d['prueba_entrega']['parentesco'] }}) @endif</div>
    </div>
    <div class="caja">
        <div class="rot">Remitente</div>
        <div>{{ $d['remitente']['nombre'] ?? '' }} · {{ $d['origen'] }}</div>
        <div class="rot" style="margin-top: 4pt;">Destinatario</div>
        <div>{{ $d['destinatario_datos']['nombre'] ?? '' }} · {{ $d['destino'] }}</div>
        <div>{{ $d['destinatario_datos']['direccion'] ?? '' }}</div>
    </div>
    <div class="caja">
        <div class="rot">Piezas</div>
        @foreach ($d['piezas'] as $p)
            <div>{{ $p['codigo'] }} · {{ $p['estado']['nombre'] }}</div>
        @endforeach
    </div>
    <div class="nota">Constancia generada el {{ now(\App\Support\Calendario\Calendario::ZONA)->format('d/m/Y H:i') }} desde el portal del cliente.</div>
</body>
</html>
