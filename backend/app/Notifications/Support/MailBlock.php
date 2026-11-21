<?php

namespace App\Notifications\Support;

use Illuminate\Support\HtmlString;

/**
 * Bloques con formato para el cuerpo de los correos (plantilla EcoLink 360,
 * 2026-11-08): tabla de datos, viñetas, código destacado y aviso.
 *
 * Cada bloque se agrega con `MailMessage::line()`. Laravel no reformatea un
 * `Htmlable` y el Markdown del correo lo deja pasar tal cual: un bloque HTML
 * (`<table>`, `<ul>`, `<div>`) en una sola línea, sin líneas en blanco, no se
 * interpreta como Markdown. Por eso el texto de otra organización que llega
 * aquí NO se escapa como Markdown (`EscapesMarkdown`) sino como HTML con
 * `e()`: un `[texto](http://…)` llega literal, y un `<a>` también.
 *
 * La versión de texto plano del correo (`vendor/mail/text/layout`) convierte
 * las celdas en "Etiqueta: valor" y las viñetas en líneas.
 */
final class MailBlock
{
    /**
     * Tabla de dos columnas: etiqueta y valor. Las filas con valor vacío se
     * omiten.
     *
     * @param  array<string, string|null>  $rows
     */
    public static function details(array $rows, ?string $title = null): HtmlString
    {
        $body = collect($rows)
            ->filter(fn (?string $value) => filled($value))
            ->map(fn (string $value, string $label) => '<tr><td class="details-label">'.self::text($label).'</td><td class="details-value">'.self::text($value).'</td></tr>')
            ->implode('');

        $caption = $title === null ? '' : '<tr><th class="details-title" colspan="2">'.self::text($title).'</th></tr>';

        return new HtmlString('<table class="details" width="100%" cellpadding="0" cellspacing="0" role="presentation">'.$caption.$body.'</table>');
    }

    /**
     * Lista con viñetas.
     *
     * @param  array<int, string>  $items
     */
    public static function bullets(array $items): HtmlString
    {
        $list = collect($items)
            ->filter(fn (string $item) => filled($item))
            ->map(fn (string $item) => '<li>'.self::text($item).'</li>')
            ->implode('');

        return new HtmlString('<ul class="bullets">'.$list.'</ul>');
    }

    /** Código destacado (por ejemplo, el de verificación de la contraseña). */
    public static function code(string $code, ?string $caption = null): HtmlString
    {
        $label = $caption === null ? '' : '<div class="code-caption">'.self::text($caption).'</div>';

        return new HtmlString('<div class="code-box">'.$label.'<div class="code-value">'.self::text($code).'</div></div>');
    }

    /**
     * Párrafo de texto normal que incluye datos de otra organización (spec
     * 001, FR-022): escapado como HTML, a diferencia de un `line()` simple.
     */
    public static function paragraph(string $text): HtmlString
    {
        return new HtmlString('<p>'.self::text($text).'</p>');
    }

    /** Aviso resaltado: lo que el destinatario debe tener en cuenta. */
    public static function note(string $text): HtmlString
    {
        return new HtmlString('<div class="note">'.self::text($text).'</div>');
    }

    /**
     * Escapa como HTML y deja todo en una línea: un salto de línea podría
     * cerrar el bloque HTML y devolver el resto al Markdown.
     */
    private static function text(string $value): string
    {
        return e(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}
