@php
    $bs = fn ($v) => 'Bs '.number_format((float) $v, 2, ',', '.');
    $pagos = [
        'QR' => 'Pago con QR', 'MENSAJERO' => 'Paga al mensajero en el recojo', 'SUCURSAL' => 'Paga en sucursal',
        'POR_COBRAR' => 'Por cobrar al destinatario', 'CREDITO' => 'Crédito (cuenta corriente)',
    ];
    $rem = $guia->remitente ?? [];
    $des = $guia->destinatario ?? [];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Guía {{ $guia->numero }}</title>
<style>
    @page { margin: 22pt 22pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #111; }
    .cab { border-bottom: 2px solid #111; padding-bottom: 6pt; margin-bottom: 8pt; }
    .empresa { font-size: 11pt; font-weight: bold; }
    .titulo { font-size: 8pt; letter-spacing: 1pt; color: #555; }
    .numero { font-family: DejaVu Sans Mono, monospace; font-size: 15pt; font-weight: bold; }
    table { width: 100%; border-collapse: collapse; }
    td { vertical-align: top; }
    .caja { border: 1px solid #999; padding: 5pt; margin-bottom: 6pt; }
    .rot { font-size: 6.5pt; color: #555; text-transform: uppercase; letter-spacing: .5pt; }
    .fuerte { font-weight: bold; font-size: 9.5pt; }
    .tot { font-size: 12pt; font-weight: bold; }
    .firma { border-top: 1px solid #111; padding-top: 3pt; text-align: center; font-size: 7pt; color: #555; }
    .nota { font-size: 6.5pt; color: #555; }
</style>
</head>
<body>
<div class="cab">
    <table><tr>
        <td>
            <div class="empresa">{{ $empresa }}</div>
            <div class="titulo">GUÍA ELECTRÓNICA · {{ $guia->servicio?->nombre ?? 'Envío' }}</div>
            <div class="numero">{{ $guia->numero }}</div>
            <div class="nota">Emitida el {{ $guia->created_at?->format('d/m/Y · H:i') }}</div>
        </td>
        <td style="width: 90pt; text-align: right;">
            <img src="{{ $qr }}" style="width: 80pt; height: 80pt;" alt="QR">
            <div class="nota">El QR abre la consulta pública de la guía.</div>
        </td>
    </tr></table>
</div>

<table><tr>
    <td style="width: 50%; padding-right: 3pt;">
        <div class="caja">
            <div class="rot">Origen</div>
            <div class="fuerte">{{ $guia->ciudadOrigen?->nombre }}</div>
            <div class="rot" style="margin-top: 4pt;">Remitente</div>
            <div>{{ $rem['nombre'] ?? '' }}</div>
            <div>{{ $rem['telefono'] ?? '' }}</div>
            <div>{{ $rem['direccion'] ?? '' }}</div>
        </div>
    </td>
    <td style="width: 50%; padding-left: 3pt;">
        <div class="caja">
            <div class="rot">Destino</div>
            <div class="fuerte">{{ $guia->ciudadDestino?->nombre }}</div>
            <div class="rot" style="margin-top: 4pt;">Destinatario</div>
            <div>{{ $des['nombre'] ?? '' }}</div>
            <div>{{ $des['telefono'] ?? '' }}</div>
            <div>{{ $des['direccion'] ?? '' }}</div>
        </div>
    </td>
</tr></table>

<div class="caja">
    <table><tr>
        <td><div class="rot">Piezas</div>{{ $guia->total_piezas }} ({{ $guia->piezas->pluck('tipo_embalaje')->filter()->unique()->map(fn ($t) => ucfirst(mb_strtolower($t)))->implode(', ') ?: 'Paquete' }})</td>
        <td><div class="rot">Peso</div>{{ number_format((float) $guia->peso_real_kg, 2, ',', '.') }} kg</td>
        <td><div class="rot">Peso tarifable</div>{{ number_format((float) $guia->peso_tarifable_kg, 2, ',', '.') }} kg</td>
    </tr></table>
    <div class="rot" style="margin-top: 4pt;">Contenido declarado</div>
    <div>{{ $guia->descripcion ?: '—' }}</div>
    @if ($guia->asegurado)
        <div class="rot" style="margin-top: 4pt;">Asegurado</div>
        <div>Valor declarado {{ $bs($guia->valor_declarado) }} · se entrega solo al destinatario con su CI</div>
    @endif
    @if ((float) $guia->monto_cod > 0)
        <div class="rot" style="margin-top: 4pt;">Contra entrega</div>
        <div>Cobrar al destinatario {{ $bs($guia->monto_cod) }}</div>
    @endif
</div>

<div class="caja">
    <table>
        <tr><td>Flete</td><td style="text-align: right;">{{ $bs($guia->importe_flete) }}</td></tr>
        <tr><td>Recargos</td><td style="text-align: right;">{{ $bs($guia->importe_recargos) }}</td></tr>
        @if ((float) $guia->importe_seguro > 0)
            <tr><td>Seguro</td><td style="text-align: right;">{{ $bs($guia->importe_seguro) }}</td></tr>
        @endif
        <tr><td class="tot">Total</td><td class="tot" style="text-align: right;">{{ $bs($guia->importe_total) }}</td></tr>
    </table>
    <div class="rot" style="margin-top: 4pt;">Forma de pago</div>
    <div>{{ $pagos[$guia->medio_pago_previsto] ?? $guia->modalidad_pago }}</div>
</div>

<div class="nota" style="margin-bottom: 26pt;">
    DECLARACIÓN DEL REMITENTE: declaro que el contenido es el indicado y que no incluye artículos prohibidos.
    El precio es referencial hasta que el mensajero valide peso y medidas en el recojo.
</div>

<table><tr>
    <td style="width: 45%;"><div class="firma">Firma del remitente</div></td>
    <td style="width: 10%;"></td>
    <td style="width: 45%;"><div class="firma">Firma y sello de recepción</div></td>
</tr></table>
<div class="nota" style="margin-top: 8pt;">Documento electrónico verificable mediante QR · {{ $enlace }}</div>
</body>
</html>
