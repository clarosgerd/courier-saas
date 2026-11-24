<x-mail::message>
# {{ $reporte }}

Adjuntamos el reporte **{{ $reporte }}** de {{ $empresa }}, del {{ \Illuminate\Support\Carbon::parse($periodo['desde'])->format('d/m/Y') }}
al {{ \Illuminate\Support\Carbon::parse($periodo['hasta'])->format('d/m/Y') }}.

Este envío está programado en StageADMIN → Reportes. Para dejar de recibirlo, pedile al administrador que lo desactive.

Saludos,<br>
El equipo de Stage
</x-mail::message>
