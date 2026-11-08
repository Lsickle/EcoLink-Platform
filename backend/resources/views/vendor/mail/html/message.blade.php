@props([
    'logoSrc' => \App\Notifications\Support\MailLogo::url(),
    'preheader' => null,
])
<x-mail::layout :logo-src="$logoSrc" :preheader="$preheader">
{{-- Cuerpo --}}
{!! $slot !!}

{{-- Enlace alternativo --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset
</x-mail::layout>
