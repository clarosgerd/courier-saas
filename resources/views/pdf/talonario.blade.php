<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Talonario {{ $desde }}–{{ $hasta }}</title>
<style>
    @page { margin: 20pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #000; }
    .pagina { page-break-after: always; }
    .pagina:last-child { page-break-after: auto; }
    .cabeza td { border: none; vertical-align: top; }
    .empresa { font-size: 12pt; font-weight: bold; text-transform: uppercase; }
    .numero { font-family: DejaVu Sans Mono, monospace; font-size: 22pt; font-weight: bold; text-align: right; }
    .rot { font-size: 6.5pt; color: #444; text-transform: uppercase; }
    table { width: 100%; border-collapse: collapse; }
    .campos td { border: 1px solid #000; height: 26pt; vertical-align: top; padding: 2pt 3pt; }
    img { width: 64pt; height: 64pt; }
</style>
</head>
<body>
    {{-- ADM-26: guías prenumeradas en media carta, con el número y su QR ya impresos. --}}
    @foreach ($guias as $g)
        <div class="pagina">
            <table class="cabeza">
                <tr>
                    <td><div class="empresa">{{ $empresa }}</div><div class="rot">Guía de envío · Talonario {{ $sucursal }}</div></td>
                    <td class="numero">{{ $g['numero'] }}-{{ $g['digito'] }}</td>
                    <td style="width: 70pt; text-align: right;"><img src="{{ $g['qr'] }}" alt="QR"></td>
                </tr>
            </table>
            <table class="campos">
                <tr><td colspan="2"><span class="rot">Remitente (nombre, CI, celular)</span></td><td colspan="2"><span class="rot">Destinatario (nombre, celular)</span></td></tr>
                <tr><td colspan="2"><span class="rot">Origen</span></td><td colspan="2"><span class="rot">Destino y dirección</span></td></tr>
                <tr><td><span class="rot">Piezas</span></td><td><span class="rot">Peso (kg)</span></td><td><span class="rot">Contenido</span></td><td><span class="rot">Importe (Bs)</span></td></tr>
                <tr><td colspan="2"><span class="rot">Pago: contado / por cobrar / crédito</span></td><td colspan="2"><span class="rot">Firma del remitente</span></td></tr>
            </table>
        </div>
    @endforeach
</body>
</html>
