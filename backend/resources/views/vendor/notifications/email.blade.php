{{--
    Plantilla de los correos de EcoLink 360 (2026-11-08). Reemplaza la de
    Laravel: saludo, líneas, botón, despedida y enlace alternativo en español.
    El logo va incrustado al enviarse (App\Notifications\Support\MailLogo).
--}}
@php
    // Vista previa en la bandeja: la primera línea de texto (no un bloque),
    // sin los escapes de Markdown (`\#` -> `#`).
    $firstTextLine = collect($introLines)->first(fn ($line) => is_string($line)) ?? '';
    $preheader = \Illuminate\Support\Str::limit(trim(preg_replace('/\\\\(.)/', '$1', $firstTextLine)), 140);
@endphp
<x-mail::message :logo-src="\App\Notifications\Support\MailLogo::src($message ?? null)" :preheader="$preheader">
{{-- Saludo --}}
@if (! empty($greeting))
# {{ $greeting }}
@elseif ($level === 'error')
# ¡Atención!
@else
# Hola,
@endif

{{-- Líneas antes del botón --}}
@foreach ($introLines as $line)
{{ $line }}

@endforeach

{{-- Botón --}}
@isset($actionText)
<?php
    $color = match ($level) {
        'success', 'error' => $level,
        default => 'primary',
    };
?>
<x-mail::button :url="$actionUrl" :color="$color">
{{ $actionText }}
</x-mail::button>
@endisset

{{-- Líneas después del botón --}}
@foreach ($outroLines as $line)
{{ $line }}

@endforeach

{{-- Despedida --}}
@if (! empty($salutation))
{{ $salutation }}
@else
Saludos,<br>
Equipo de {{ config('app.name') }}
@endif

{{-- Enlace alternativo al botón --}}
@isset($actionText)
<x-slot:subcopy>
Si el botón «{{ $actionText }}» no funciona, copie y pegue este enlace en su navegador: <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
