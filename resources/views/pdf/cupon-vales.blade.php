<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Vales {{ $lote }}</title>
<style>
    @page { margin: 22pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #111; }
    table { width: 100%; border-collapse: separate; border-spacing: 8pt; }
    td.vale { border: 1px dashed #777; padding: 8pt; width: 50%; vertical-align: top; }
    .rot { font-size: 7pt; color: #555; text-transform: uppercase; }
    .codigo { font-family: DejaVu Sans Mono, monospace; font-size: 15pt; font-weight: bold; letter-spacing: 1pt; }
    .valor { font-size: 13pt; font-weight: bold; margin: 3pt 0; }
    img { float: right; width: 70pt; height: 70pt; }
</style>
</head>
<body>
    {{-- ADM-24: vales imprimibles de un lote de cupones (tarjeta con código y QR). --}}
    <table>
        @foreach ($vales->chunk(2) as $fila)
            <tr>
                @foreach ($fila as $v)
                    <td class="vale">
                        <img src="{{ $v['qr'] }}" alt="QR">
                        <div class="rot">Cupón · {{ $empresa }}</div>
                        <div class="valor">{{ $v['valor_texto'] }}</div>
                        <div class="codigo">{{ $v['codigo'] }}</div>
                        <div>{{ $v['descripcion'] }}</div>
                        <div class="rot">Válido {{ $v['vigente_hasta'] ? 'hasta el '.$v['vigente_hasta'] : 'sin vencimiento' }}</div>
                    </td>
                @endforeach
                @if ($fila->count() === 1)<td></td>@endif
            </tr>
        @endforeach
    </table>
</body>
</html>
