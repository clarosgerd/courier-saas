<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    {{-- ADM-19: etiquetas para pegar en los estantes, 3 por fila en A4. Tabla (no flex/grid): DomPDF no los soporta. --}}
    <style>
        @page { margin: 12mm; }
        body { font-family: sans-serif; margin: 0; }
        h1 { font-size: 12px; font-weight: normal; color: #555; margin: 0 0 6mm; }
        table { width: 100%; border-collapse: collapse; }
        td { width: 33.33%; border: 1px dashed #999; text-align: center; padding: 4mm 2mm; vertical-align: top; }
        .codigo { font-size: 22px; font-weight: bold; letter-spacing: 1px; margin-top: 2mm; }
        .tipo { font-size: 9px; text-transform: uppercase; color: #555; }
    </style>
</head>
<body>
    <h1>{{ $zona->almacen->nombre }} · Zona {{ $zona->codigo }} — {{ $zona->nombre }}</h1>
    <table>
        @foreach ($etiquetas->chunk(3) as $fila)
            <tr>
                @foreach ($fila as $e)
                    <td>
                        <img src="{{ $e['qr'] }}" width="110" height="110">
                        <div class="codigo">{{ $e['codigo'] }}</div>
                        <div class="tipo">{{ $e['tipo'] }}</div>
                    </td>
                @endforeach
                @for ($i = $fila->count(); $i < 3; $i++)
                    <td style="border: none"></td>
                @endfor
            </tr>
        @endforeach
    </table>
</body>
</html>
