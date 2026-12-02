<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>{{ $titulo }}</title>
<style>
    @page { margin: 18pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8pt; color: #000; }
    table { width: 100%; border-collapse: separate; border-spacing: 6pt; }
    td.st { border: 1px solid #000; padding: 6pt; width: 33%; vertical-align: top; height: {{ $alto }}pt; }
    .empresa { font-weight: bold; font-size: 9pt; text-transform: uppercase; }
    .codigo { font-family: DejaVu Sans Mono, monospace; font-size: 11pt; font-weight: bold; margin: 3pt 0; }
    .nota { font-size: 7pt; }
    img { width: 56pt; height: 56pt; }
</style>
</head>
<body>
    {{-- ADM-27: vista previa del sticker prenumerado o etiquetas de núcleo de los rollos. --}}
    <table>
        @foreach ($items->chunk(3) as $fila)
            <tr>
                @foreach ($fila as $i)
                    <td class="st">
                        <div class="empresa">{{ $empresa }}</div>
                        <div class="codigo">{{ $i['codigo'] }}</div>
                        <img src="{{ $i['qr'] }}" alt="QR">
                        <div class="nota">{{ $i['nota'] }}</div>
                    </td>
                @endforeach
                @for ($k = $fila->count(); $k < 3; $k++)<td></td>@endfor
            </tr>
        @endforeach
    </table>
</body>
</html>
