<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 8mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #000; }
        .aviso { background: #000; color: #fff; text-align: center; font-weight: bold; font-size: 13px; padding: 4px; }
        .codigo { text-align: center; font-size: 30px; font-weight: bold; margin: 10px 0 4px; letter-spacing: 1px; }
        .sub { text-align: center; font-size: 11px; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 2px 0; vertical-align: top; }
        td.k { width: 32%; font-weight: bold; }
    </style>
</head>
<body>
    <div class="aviso">RETENIDO · SIN GUÍA</div>
    <div class="codigo">{{ $b->codigo_provisional }}</div>
    <div class="sub">No viaja hasta que {{ $origen?->abreviatura }} registre su guía</div>
    <table>
        <tr><td class="k">Origen</td><td>{{ $origen?->abreviatura }} · {{ $origen?->name }}</td></tr>
        <tr><td class="k">Recibido en</td><td>{{ $recepcion?->abreviatura }} · {{ $fecha }}</td></tr>
        @if ($b->datos_visibles)
            <tr><td class="k">En el paquete</td><td>{{ $b->datos_visibles }}</td></tr>
        @endif
        @if ($b->descripcion)
            <tr><td class="k">Descripción</td><td>{{ $b->descripcion }}</td></tr>
        @endif
    </table>
</body>
</html>
