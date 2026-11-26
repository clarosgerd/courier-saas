<x-mail::message>
# Tu envío {{ $numero }}: {{ $estado }}

@if ($destinatario)
El envío a **{{ $destinatario }}** cambió de estado: **{{ $estado }}**.
@else
Tu envío cambió de estado: **{{ $estado }}**.
@endif

<x-mail::button :url="$enlace">
Ver el seguimiento
</x-mail::button>

Podés elegir qué avisos recibir desde tu perfil, en Notificaciones.

Saludos,<br>
{{ $empresa }}
</x-mail::message>
