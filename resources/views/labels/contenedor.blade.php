<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $c->codigo }}</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; margin: 0; padding: 10px; }
        .destino { font-size: 54px; font-weight: bold; text-align: center; letter-spacing: 2px; }
        .codigo { font-size: 22px; font-weight: bold; text-align: center; margin: 6px 0; letter-spacing: 1px; }
        .qr { text-align: center; margin: 8px 0; }
        .label { font-size: 9px; text-transform: uppercase; color: #555; }
        .value { font-size: 14px; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        td { padding: 4px 2px; border-top: 1px solid #000; vertical-align: top; }
    </style>
</head>
<body>
    {{-- LOG-08: etiqueta del contenedor (saca, bulto, pallet): se lee igual que una pieza. --}}
    <div class="destino">{{ $c->sucursalDestino?->abreviatura ?: $c->sucursalDestino?->name }}</div>
    <div class="codigo">{{ $c->codigo }}</div>
    <div class="qr"><img src="{{ $qr }}" width="150" height="150"></div>
    <table>
        <tr>
            <td><div class="label">Tipo</div><div class="value">{{ $c->tipo }}</div></td>
            <td><div class="label">Origen</div><div class="value">{{ $c->sucursalOrigen?->abreviatura ?: $c->sucursalOrigen?->name }}</div></td>
        </tr>
        <tr>
            <td><div class="label">Piezas</div><div class="value">{{ $piezas }}</div></td>
            <td><div class="label">Peso</div><div class="value">{{ rtrim(rtrim(number_format($peso, 2), '0'), '.') }} kg</div></td>
        </tr>
        <tr>
            <td><div class="label">Precinto</div><div class="value">{{ $c->precinto ?: '—' }}</div></td>
            <td><div class="label">Cerrado</div><div class="value">{{ $c->cerrado_en ? substr((string) $c->getRawOriginal('cerrado_en'), 0, 16) : 'Abierto' }}</div></td>
        </tr>
    </table>
</body>
</html>
