<x-mail::layout>
    {{-- Encabezado --}}
    <x-slot:header>
        {{ config('app.name') }}
    </x-slot:header>

    {{-- Cuerpo --}}
    {{ $slot }}

    {{-- Enlace alternativo --}}
    @isset($subcopy)
        <x-slot:subcopy>
            {{ $subcopy }}
        </x-slot:subcopy>
    @endisset

    {{-- Pie --}}
    <x-slot:footer>
        Este es un mensaje automático de {{ config('app.name') }}; por favor no lo responda.
        {{ rtrim((string) config('app.frontend_url'), '/') }}
        © {{ date('Y') }} {{ config('app.name') }}. Todos los derechos reservados.
    </x-slot:footer>
</x-mail::layout>
