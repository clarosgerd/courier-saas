<x-mail::message>
# ¡Hola, {{ $solicitud->contacto_nombre }}!

Recibimos la solicitud para dar de alta **{{ $solicitud->nombre_empresa }}** en Stage.

- **Subdominio pedido:** {{ $solicitud->slug }}.{{ parse_url(config('app.url'), PHP_URL_HOST) }}
- **Correo de contacto:** {{ $solicitud->email }}

Nuestro equipo la revisa y te escribimos a este correo con el acceso de administrador de tu empresa.

Saludos,<br>
El equipo de Stage
</x-mail::message>
