@php
    /*
     * Versión de texto plano (plantilla EcoLink 360, 2026-11-08). Los bloques
     * de App\Notifications\Support\MailBlock llegan como HTML: las celdas se
     * vuelven "Etiqueta: valor" y las viñetas, líneas con guion, antes de
     * quitar las etiquetas.
     */
    $plain = static function ($html): string {
        $html = preg_replace('#</t[dh]>\s*<t[dh][^>]*>#i', ': ', (string) $html);
        $html = preg_replace('#<li[^>]*>#i', "\n- ", $html);
        $html = preg_replace('#</(tr|ul|div|p)>|<br\s*/?>#i', "\n", $html);

        return trim(preg_replace("/\n{3,}/", "\n\n", strip_tags($html)));
    };
@endphp
{!! $plain($header ?? '') !!}

{!! $plain($slot) !!}
@isset($subcopy)

{!! $plain($subcopy) !!}
@endisset

{!! $plain($footer ?? '') !!}
