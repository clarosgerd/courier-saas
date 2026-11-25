<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 0; size: 4in 6in; }
        body { font-family: sans-serif; font-size: 11px; margin: 0; padding: 8px; }
        .tracking { font-size: 20px; font-weight: bold; text-align: center; margin-bottom: 4px; letter-spacing: 1px; }
        .qr { text-align: center; margin-bottom: 6px; }
        .section { border-top: 1px solid #000; padding-top: 4px; margin-top: 4px; }
        .label { font-size: 9px; text-transform: uppercase; color: #555; }
        .value { font-size: 12px; font-weight: bold; }
        table { width: 100%; }
        td { vertical-align: top; }
        .etiqueta { page-break-after: always; }
        .etiqueta:last-child { page-break-after: auto; }
        .bulto { font-size: 14px; font-weight: bold; text-align: center; margin-bottom: 4px; }
    </style>
</head>
<body>
    {{-- Una etiqueta (página 4x6") por pieza: cada bulto lleva su propio código. --}}
    @foreach ($etiquetas as ['pieza' => $pieza, 'qrDataUri' => $qrDataUri])
    <div class="etiqueta">
        <div class="tracking">{{ $pieza->codigo }}</div>
        <div class="bulto">Bulto {{ $pieza->nro_pieza }} de {{ $guia->total_piezas }}@if ($pieza->peso_kg) · {{ rtrim(rtrim(number_format((float) $pieza->peso_kg, 2), '0'), '.') }} kg @endif</div>
        <div class="qr"><img src="{{ $qrDataUri }}" width="130" height="130"></div>

        <div class="section">
            <div class="label">Destinatario</div>
            <div class="value">{{ $guia->destinatario['nombre'] }}</div>
            <div>{{ $guia->destinatario['telefono'] }}</div>
            <div>{{ $guia->destinatario['direccion'] }}</div>
        </div>

        <div class="section">
            <table>
                <tr>
                    <td>
                        <div class="label">Origen</div>
                        <div class="value">{{ $guia->ciudadOrigen->nombre }}</div>
                    </td>
                    <td>
                        <div class="label">Destino</div>
                        <div class="value">{{ $guia->ciudadDestino->nombre }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <div class="section">
            <table>
                <tr>
                    <td>
                        <div class="label">Pago</div>
                        <div class="value">{{ $guia->modalidad_pago === 'COD' ? 'Contra entrega' : $guia->modalidad_pago }}</div>
                    </td>
                    <td>
                        <div class="label">{{ $guia->modalidad_pago === 'COD' ? 'Monto a cobrar' : '' }}</div>
                        <div class="value">{{ $guia->modalidad_pago === 'COD' ? 'Bs '.number_format((float) $guia->monto_cod, 2) : '' }}</div>
                    </td>
                </tr>
            </table>
        </div>

        <div class="section">
            <div class="label">Remitente</div>
            <div>{{ $guia->remitente['nombre'] }} — {{ $guia->remitente['telefono'] }}</div>
        </div>
    </div>
    @endforeach
</body>
</html>
