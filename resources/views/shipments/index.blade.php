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
        .badge-PRE, .badge-RAS { background: #f3f4f6; color: #374151; }
        .badge-REC { background: #e0e7ff; color: #3730a3; }
        .badge-ALO, .badge-CON { background: #ede9fe; color: #5b21b6; }
        .badge-DES, .badge-VUE, .badge-HUB, .badge-ARR, .badge-ALD { background: #dbeafe; color: #1e40af; }
        .badge-RUT { background: #ffedd5; color: #9a3412; }
        .badge-ENT { background: #d1fae5; color: #065f46; }
        .badge-NEN { background: #fef3c7; color: #92400e; }
        .badge-CUS { background: #fde8d0; color: #78350f; }
        .badge-DEV, .badge-ANU { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <h1>Guías de {{ tenant('id') }}</h1>
    <p>{{ $guias->count() }} guías.</p>

    <table>
        <thead>
            <tr>
                <th>Número</th>
                <th>Destinatario</th>
                <th>Ruta</th>
                <th>Mensajero</th>
                <th>COD</th>
                <th>Estado</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($guias as $guia)
                <tr>
                    <td>{{ $guia->numero }}-{{ $guia->digito_verif }}</td>
                    <td>{{ $guia->destinatario['nombre'] ?? '—' }}</td>
                    <td>{{ $guia->ciudadOrigen?->nombre }} → {{ $guia->ciudadDestino?->nombre }}</td>
                    <td>{{ $guia->courier?->name ?? '—' }}</td>
                    <td>{{ $guia->modalidad_pago === 'COD' ? 'Bs ' . number_format($guia->monto_cod, 2) : '—' }}</td>
                    <td><span class="badge badge-{{ $guia->estado }}">{{ $guia->estado }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6">Todavía no hay guías.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
