<x-mail::message>
# Nuevo acceso a StageADMIN de {{ $empresa }}

Generamos una contraseña temporal nueva para tu usuario. La anterior ya no funciona.

- **Usuario:** {{ $email }}
- **Contraseña temporal:** `{{ $passwordTemporal }}`

Al ingresar te vamos a pedir que elijas una contraseña propia.

<x-mail::button :url="$loginUrl">
Ingresar a StageADMIN
</x-mail::button>

Si no pediste este cambio, avisanos respondiendo este correo.

Saludos,<br>
El equipo de Stage
</x-mail::message>
