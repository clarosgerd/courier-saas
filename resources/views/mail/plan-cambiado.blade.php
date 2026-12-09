<x-mail::message>
# Cambio de plan en {{ $empresa }}

@if ($nuevo)
Tu empresa pasó {{ $anterior ? 'del plan **'.$anterior->name.'** al' : 'al' }} plan **{{ $nuevo->name }}**:

- **Guías incluidas por mes:** {{ number_format($nuevo->included_shipments, 0, ',', '.') }}
- **Precio de referencia:** Bs {{ number_format((float) $nuevo->monthly_price, 2, ',', '.') }}/mes
- **Guía adicional:** Bs {{ number_format((float) $nuevo->extra_shipment_price, 2, ',', '.') }}
@foreach ($nuevo->caracteristicas() as $caracteristica)
- {{ $caracteristica }}
@endforeach
@else
Tu empresa ya no tiene el plan **{{ $anterior?->name }}** asignado. Te vamos a contactar para definir el plan que mejor te queda.
@endif

Por ahora no se cobra nada: el uso de cada mes solo se mide.

<x-mail::button :url="$loginUrl">
Ingresar a StageADMIN
</x-mail::button>

Si tenés dudas, respondé este correo.

Saludos,<br>
El equipo de Stage
</x-mail::message>
