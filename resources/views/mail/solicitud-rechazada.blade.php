<x-mail::message>
# Hola, {{ $solicitud->contacto_nombre }}

Revisamos la solicitud de alta de **{{ $solicitud->nombre_empresa }}** y por ahora no pudimos aprobarla.

**Motivo:** {{ $solicitud->motivo_rechazo }}

Si querés, podés responder a este correo o enviar una nueva solicitud con los datos corregidos.

Saludos,<br>
El equipo de Stage
</x-mail::message>
