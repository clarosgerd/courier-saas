<x-mail::message>
@if ($motivo === 'invitacion')
# Hola {{ $usuario->name }}, te dieron acceso a {{ $empresa }}

Ya tenés usuario en el sistema de {{ $empresa }} con el rol **{{ $rol }}**.
@else
# Nuevo acceso a {{ $empresa }}

Un administrador generó una contraseña temporal nueva para tu usuario. La anterior ya no funciona y se cerraron tus sesiones abiertas.
@endif

- **Empresa:** {{ $dominio }}
- **Usuario:** {{ $usuario->email }}
- **Contraseña temporal:** `{{ $passwordTemporal }}`

Ingresá desde la app de {{ $empresa }}. Al entrar te vamos a pedir que elijas una contraseña propia.

Si no esperabas este correo, avisale al administrador de {{ $empresa }}.

Saludos,<br>
El equipo de Stage
</x-mail::message>
