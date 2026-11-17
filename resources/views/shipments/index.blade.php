<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Guías — {{ tenant('id') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #1f2937; }
        h1 { font-size: 1.25rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
        th, td { text-align: left; padding: 0.5rem 0.75rem; border-bottom: 1px solid #e5e7eb; font-size: 0.9rem; }
        th { background: #f9fafb; }
        .badge { padding: 0.15rem 0.5rem; border-radius: 0.25rem; font-size: 0.75rem; font-weight: 600; }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-delivered { background: #d1fae5; color: #065f46; }
        .badge-in_transit { background: #dbeafe; color: #1e40af; }
        .badge-cancelled, .badge-failed { background: #fee2e2; color: #991b1b; }
        .badge-picked_up { background: #e0e7ff; color: #3730a3; }
    </style>
</head>
<body>
    <h1>Guías de {{ tenant('id') }}</h1>
    <p>{{ $shipments->count() }} guías.</p>

    <table>
        <thead>
            <tr>
                <th>Tracking</th>
                <th>Destinatario</th>
                <th>Ruta</th>
                <th>Mensajero</th>
                <th>COD</th>
                <th>Estado</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($shipments as $shipment)
                <tr>
                    <td>{{ $shipment->tracking_number }}</td>
                    <td>{{ $shipment->recipient_name }}</td>
                    <td>{{ $shipment->origin_city }} → {{ $shipment->destination_city }}</td>
                    <td>{{ $shipment->courier?->name ?? '—' }}</td>
                    <td>{{ $shipment->payment_type === 'cod' ? 'Bs ' . number_format($shipment->cod_amount, 2) : '—' }}</td>
                    <td><span class="badge badge-{{ $shipment->status }}">{{ $shipment->status }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6">Todavía no hay guías.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
