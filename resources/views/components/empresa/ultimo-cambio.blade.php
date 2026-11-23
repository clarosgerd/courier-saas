@props(['modelo'])
@php
    // "Último cambio por… el…" (StageADMIN, sección 9 de la spec) -- del activity_log de ESTA empresa.
    $ultimo = \Spatie\Activitylog\Models\Activity::forSubject($modelo)->with('causer')->latest('id')->first();
@endphp
@if ($ultimo)
    <p {{ $attributes->merge(['class' => 'text-xs text-muted']) }}>
        Último cambio por <span class="font-semibold text-ink">{{ $ultimo->causer?->name ?? 'el sistema' }}</span>
        el {{ $ultimo->created_at->format('d/m/Y H:i') }}
    </p>
@endif
