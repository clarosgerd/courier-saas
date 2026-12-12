<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 12mm; }
        body { font-family: sans-serif; font-size: 9px; color: #111; }
        h1 { font-size: 15px; margin: 0; }
        .sub { color: #555; margin: 2px 0 8px; }
        .resumen { margin-bottom: 8px; }
        .resumen span { display: inline-block; margin-right: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #eef2f6; text-align: left; padding: 4px; border-bottom: 1px solid #999; }
        td { padding: 3px 4px; border-bottom: 1px solid #e5e5e5; vertical-align: top; }
        td.num { text-align: right; }
        .nota { color: #a15c00; margin-top: 6px; }
    </style>
</head>
<body>
    <h1>{{ $reporte->nombre() }}</h1>
    <div class="sub">
        {{ $empresa }} · {{ \Illuminate\Support\Carbon::parse($filtros['desde'] ?? today()->subDays(29))->format('d/m/Y') }}
        al {{ \Illuminate\Support\Carbon::parse($filtros['hasta'] ?? today())->format('d/m/Y') }}
        · generado {{ now(\App\Support\Calendario\Calendario::ZONA)->format('d/m/Y H:i') }}
    </div>

    @if ($resumen)
        <div class="resumen">
            @foreach ($resumen as $clave => $valor)
                @if (is_scalar($valor) || $valor === null)
                    <span><strong>{{ str_replace('_', ' ', ucfirst($clave)) }}:</strong> {{ $valor ?? '—' }}</span>
                @endif
            @endforeach
        </div>
    @endif

    <table>
        <thead>
            <tr>@foreach ($reporte->columnas() as $titulo)<th>{{ $titulo }}</th>@endforeach</tr>
        </thead>
        <tbody>
            @forelse ($filas as $fila)
                <tr>
                    @foreach (array_keys($reporte->columnas()) as $c)
                        <td @class(['num' => is_int($fila[$c] ?? null) || is_float($fila[$c] ?? null)])>
                            {{ is_float($fila[$c] ?? null) ? number_format($fila[$c], 2, ',', '.') : ($fila[$c] ?? '') }}
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($reporte->columnas()) }}">Sin datos en el período.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($truncado)
        <p class="nota">El PDF muestra las primeras {{ \App\Support\Reportes\CatalogoReportes::MAX_FILAS_PDF }} filas; para el detalle completo, exportá a Excel.</p>
    @endif
</body>
</html>
