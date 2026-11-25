<x-mail::message>
# Excepciones detectadas

El control de {{ $empresa }} detectó {{ count($excepciones) }} excepción(es) que piden atención:

<x-mail::table>
| Severidad | Tipo | Detalle |
|:--|:--|:--|
@foreach ($excepciones as $e)
| {{ $e->severidad }} | {{ str_replace('_', ' ', $e->tipo) }} | {{ $e->detalle }} |
@endforeach
</x-mail::table>

Gestionalas desde la bandeja de excepciones (asignar responsable, comentar y resolver).

Saludos,<br>
El equipo de Stage
</x-mail::message>
