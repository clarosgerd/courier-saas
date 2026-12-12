@php
    $n = fn ($v) => number_format((float) $v, 2, '.', ',');
    $cant = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Factura {{ $numero }}</title>
<style>
    @page { margin: 28pt 30pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #111; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; }
    .emisor { font-size: 7.5pt; line-height: 1.35; }
    .emisor b { font-size: 9.5pt; }
    .datos td { padding: 1pt 0; }
    .rot { font-weight: bold; padding-right: 6pt; white-space: nowrap; }
    .titulo { text-align: center; margin: 12pt 0 2pt; font-size: 14pt; font-weight: bold; letter-spacing: 1pt; }
    .subtitulo { text-align: center; font-size: 7.5pt; margin-bottom: 10pt; }
    .detalle th { background: #eee; border: 1px solid #999; padding: 3pt; font-size: 7pt; }
    .detalle td { border: 1px solid #999; padding: 3pt; }
    .num { text-align: right; white-space: nowrap; }
    .totales td { padding: 2pt 3pt; }
    .totales .rot { text-align: right; }
    .letras { margin-top: 6pt; }
    .pie { margin-top: 14pt; text-align: center; font-size: 7pt; line-height: 1.4; }
    .sello { position: fixed; top: 300pt; left: 0; right: 0; text-align: center; font-size: 44pt; font-weight: bold; color: #c00; opacity: .18; transform: rotate(-25deg); }
    .aviso { border: 1px solid #c00; color: #c00; padding: 4pt; text-align: center; font-weight: bold; margin-bottom: 8pt; }
</style>
</head>
<body>
@if ($simulada)
    <div class="aviso">FACTURA SIMULADA · SIN VALOR FISCAL · no fue enviada a ERPbo ni al SIN</div>
@endif
@if ($anulada)
    <div class="sello">ANULADA</div>
@endif

<table><tr>
    <td style="width: 55%;" class="emisor">
        <b>{{ $emisor['razon_social'] }}</b><br>
        {{ $emisor['sucursal'] }}<br>
        No. Punto de Venta {{ $emisor['punto_venta'] }}<br>
        @if ($emisor['direccion']){{ $emisor['direccion'] }}<br>@endif
        @if ($emisor['telefono'])Teléfono: {{ $emisor['telefono'] }}<br>@endif
        @if ($emisor['municipio']){{ $emisor['municipio'] }}@endif
    </td>
    <td style="width: 45%;">
        <table class="datos">
            <tr><td class="rot">NIT</td><td>{{ $emisor['nit'] }}</td></tr>
            <tr><td class="rot">FACTURA N°</td><td>{{ $numero }}</td></tr>
            <tr><td class="rot">CÓD. AUTORIZACIÓN</td><td style="font-family: DejaVu Sans Mono, monospace; font-size: 7pt;">{!! implode('<br>', array_map('e', str_split((string) $cuf, 30))) !!}</td></tr>
        </table>
    </td>
</tr></table>

@if ($nota_credito)
    <div class="titulo">NOTA CRÉDITO - DÉBITO</div>
    <div class="subtitulo">(Por devolución)</div>
@else
    <div class="titulo">FACTURA</div>
    <div class="subtitulo">(Con Derecho a Crédito Fiscal)</div>
@endif

<table class="datos" style="margin-bottom: 8pt;"><tr>
    <td style="width: 60%;">
        <table class="datos">
            <tr><td class="rot">Fecha:</td><td>{{ $fecha }}</td></tr>
            <tr><td class="rot">Nombre/Razón Social:</td><td>{{ $comprador['razon_social'] }}</td></tr>
        </table>
    </td>
    <td style="width: 40%;">
        <table class="datos">
            <tr><td class="rot">NIT/CI/CEX:</td><td>{{ $comprador['documento'] }}@if ($comprador['complemento'])-{{ $comprador['complemento'] }}@endif</td></tr>
            <tr><td class="rot">Cod. Cliente:</td><td>{{ $comprador['codigo'] }}</td></tr>
        </table>
    </td>
</tr></table>

@if ($contingencia ?? null)
<table class="datos" style="margin-bottom: 8pt;">
    <tr><td class="rot" style="width: 30%;">Factura de contingencia CAFC:</td><td>{{ $contingencia['cafc'] }} · N° {{ $contingencia['numero'] }} · {{ $contingencia['fecha'] }}</td></tr>
</table>
@endif
@if ($nota_credito && $origen)
<table class="datos" style="margin-bottom: 8pt;">
    <tr><td class="rot" style="width: 30%;">Factura original N°:</td><td>{{ $origen['numero'] }}</td></tr>
    <tr><td class="rot">Cód. autorización de la factura:</td><td style="font-family: DejaVu Sans Mono, monospace; font-size: 7pt;">{{ $origen['cuf'] }}</td></tr>
    <tr><td class="rot">Fecha de la factura:</td><td>{{ $origen['fecha'] }}</td></tr>
</table>
<div style="font-weight: bold; margin-bottom: 3pt;">DETALLE DE LA DEVOLUCIÓN O RESCISIÓN DE SERVICIO</div>
@endif
<table class="detalle">
    <thead><tr>
        <th style="width: 13%;">CÓDIGO PRODUCTO / SERVICIO</th>
        <th style="width: 8%;">CANTIDAD</th>
        <th style="width: 12%;">UNIDAD DE MEDIDA</th>
        <th>DESCRIPCIÓN</th>
        <th style="width: 11%;">PRECIO UNITARIO</th>
        <th style="width: 9%;">DESCUENTO</th>
        <th style="width: 11%;">SUBTOTAL</th>
    </tr></thead>
    <tbody>
    @foreach ($lineas as $l)
        <tr>
            <td>{{ $l['codigo'] }}</td>
            <td class="num">{{ $cant($l['cantidad']) }}</td>
            <td>{{ $l['unidad'] }}</td>
            <td>{{ $l['descripcion'] }}</td>
            <td class="num">{{ $n($l['precio']) }}</td>
            <td class="num">{{ $n($l['descuento']) }}</td>
            <td class="num">{{ $n($l['subtotal']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

@if ($nota_credito)
<table class="totales" style="margin-top: 4pt;">
    <tr><td style="width: 55%;"></td><td class="rot">MONTO TOTAL DEVUELTO Bs</td><td class="num" style="width: 11%;"><b>{{ $n($total) }}</b></td></tr>
    <tr><td></td><td class="rot">MONTO DESCUENTO CRÉDITO DÉBITO Bs</td><td class="num">0.00</td></tr>
    <tr><td></td><td class="rot">MONTO EFECTIVO DEL CRÉDITO O DÉBITO (13% del total devuelto) Bs</td><td class="num">{{ $n($credito_fiscal) }}</td></tr>
</table>
@else
<table class="totales" style="margin-top: 4pt;">
    <tr><td style="width: 55%;"></td><td class="rot">SUBTOTAL Bs</td><td class="num" style="width: 11%;">{{ $n($total) }}</td></tr>
    <tr><td></td><td class="rot">DESCUENTO Bs</td><td class="num">0.00</td></tr>
    <tr><td></td><td class="rot">TOTAL Bs</td><td class="num">{{ $n($total) }}</td></tr>
    <tr><td></td><td class="rot">MONTO GIFT CARD Bs</td><td class="num">0.00</td></tr>
    <tr><td></td><td class="rot">MONTO A PAGAR Bs</td><td class="num"><b>{{ $n($total) }}</b></td></tr>
    <tr><td></td><td class="rot">IMPORTE BASE CRÉDITO FISCAL Bs</td><td class="num">{{ $n($total) }}</td></tr>
</table>
@endif

<div class="letras"><b>Son:</b> {{ $en_letras }}</div>

<table style="margin-top: 14pt;"><tr>
    <td class="pie" style="text-align: center;">
        {{ $leyenda_pais }}<br><br>
        @if ($leyenda){{ $leyenda }}<br><br>@endif
        "{{ $leyenda_estado }}"
    </td>
    @if ($qr)
        <td style="width: 100pt; text-align: right;"><img src="{{ $qr }}" style="width: 90pt; height: 90pt;" alt="QR"></td>
    @endif
</tr></table>
</body>
</html>
