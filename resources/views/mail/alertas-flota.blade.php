<x-mail::message>
# Alertas de la flota

Buen día. Esto es lo que pide atención hoy en la flota de {{ $empresa }}:

<x-mail::table>
| Prioridad | Vehículo | Qué pasa |
|:--|:--|:--|
@foreach ($alertas as $a)
| {{ ['ALTA' => 'Urgente', 'MEDIA' => 'Pronto', 'BAJA' => 'A tener en cuenta'][$a['nivel']] ?? $a['nivel'] }} | {{ $a['vehiculo']['placa'] }} | {{ $a['detalle'] }} |
@endforeach
</x-mail::table>

Los detalles están en la ficha de cada vehículo (StageADMIN → Flota). Para dejar de recibir este
resumen, desactivalo en Empresa → Flota (aviso diario).

Saludos,<br>
El equipo de Stage
</x-mail::message>
