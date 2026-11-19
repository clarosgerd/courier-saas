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
    </style>
</head>
<body>
    <div class="tracking">{{ $shipment->tracking_number }}</div>
    <div class="qr"><img src="{{ $qrDataUri }}" width="130" height="130"></div>

    <div class="section">
        <div class="label">Destinatario</div>
        <div class="value">{{ $shipment->recipient_name }}</div>
        <div>{{ $shipment->recipient_phone }}</div>
        <div>{{ $shipment->recipient_address }}</div>
    </div>

    <div class="section">
        <table>
            <tr>
                <td>
                    <div class="label">Origen</div>
                    <div class="value">{{ $shipment->origin_city }}</div>
                </td>
                <td>
                    <div class="label">Destino</div>
                    <div class="value">{{ $shipment->destination_city }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section">
        <table>
            <tr>
                <td>
                    <div class="label">Pago</div>
                    <div class="value">{{ $shipment->payment_type === 'cod' ? 'Contra entrega' : 'Prepagado' }}</div>
                </td>
                <td>
                    <div class="label">{{ $shipment->payment_type === 'cod' ? 'Monto a cobrar' : '' }}</div>
                    <div class="value">{{ $shipment->payment_type === 'cod' ? 'Bs '.number_format((float) $shipment->cod_amount, 2) : '' }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section">
        <div class="label">Remitente</div>
        <div>{{ $shipment->sender_name }} — {{ $shipment->sender_phone }}</div>
    </div>
</body>
</html>
