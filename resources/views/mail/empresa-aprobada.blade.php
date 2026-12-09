<x-mail::message>
# ¡{{ $solicitud->nombre_empresa }} ya está activa!

Hola, {{ $solicitud->contacto_nombre }}. Aprobamos tu solicitud: tu empresa ya tiene su sitio y su panel de administración (StageADMIN).

- **Sitio público:** [{{ $dominio }}]({{ $sitioUrl }})
- **Usuario:** {{ $solicitud->email }}
- **Contraseña temporal:** `{{ $passwordTemporal }}`

La primera vez que ingreses te vamos a pedir que elijas una contraseña propia.

<x-mail::button :url="$loginUrl">
Ingresar a StageADMIN
</x-mail::button>

Tu empresa arranca en **período de prueba**.

Saludos,<br>
El equipo de Stage
</x-mail::message>
