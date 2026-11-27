<?php

namespace App\Services\Notifications;

use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use App\Notifications\Inbox\InboxMessage;
use App\Services\SecurityEventLogger;

/**
 * Spec 023 (research R3; FR-005, FR-006, FR-008): textos de la bandeja con
 * `{variables}`.
 *
 *   - `validate()`: al guardar, solo `{nombre}` de la lista del aviso; una
 *     variable desconocida o una llave mal formada se devuelve en la lista
 *     de inválidas (422 `UNKNOWN_VARIABLE`).
 *   - `render()`: estricto; un parámetro faltante lanza
 *     `TemplateRenderException`. Mismo reemplazo que `InboxMessage` (una
 *     línea, una sola pasada).
 *   - `renderWithFallback()`: el texto vigente; si falla (variable que el
 *     aviso ya no expone, parámetro faltante, vacío o demasiado largo) usa el
 *     texto por defecto del sistema y registra (solo si el texto fue
 *     editado: uno igual al default se arma y recorta como en la 022)
 *     `NOTIFICATION_TEMPLATE_RENDER_FAILED` (código, versión y motivo; sin
 *     el texto ni los valores). Sin plantilla, el default sin registrar.
 */
final class TemplateRenderer
{
    public const TITLE_MAX = InboxMessage::TITLE_MAX;

    public const BODY_MAX = InboxMessage::BODY_MAX;

    /**
     * @param  list<string>  $allowed
     * @return list<string> variables desconocidas (sin llaves) y llaves sueltas (`{` o `}`), sin repetir y en orden de aparición
     */
    public static function validate(string $text, array $allowed): array
    {
        $invalid = [];

        preg_match_all('/\{([^{}]*)\}/u', $text, $matches);

        foreach ($matches[1] as $name) {
            if (preg_match('/^[a-z_]+$/', $name) !== 1 || ! in_array($name, $allowed, true)) {
                $invalid[] = $name;
            }
        }

        $leftover = (string) preg_replace('/\{[^{}]*\}/u', '', $text);

        foreach (['{', '}'] as $brace) {
            if (str_contains($leftover, $brace)) {
                $invalid[] = $brace;
            }
        }

        return array_values(array_unique($invalid));
    }

    /**
     * Para la API (acuerdo con el frontend): variables con nombre bien formado
     * que el aviso no ofrece, aparte de las llaves sueltas, vacías o con un
     * nombre mal formado (`malformed`).
     *
     * @param  list<string>  $allowed
     * @return array{unknown: list<string>, malformed: bool}
     */
    public static function inspect(string $text, array $allowed): array
    {
        $unknown = [];
        $malformed = false;

        foreach (self::validate($text, $allowed) as $invalid) {
            if (preg_match('/^[a-z_]+$/', $invalid) === 1) {
                $unknown[] = $invalid;
            } else {
                $malformed = true;
            }
        }

        return ['unknown' => $unknown, 'malformed' => $malformed];
    }

    /**
     * @param  array<string, string|int|float|null>  $params
     *
     * @throws TemplateRenderException
     */
    public static function render(string $text, array $params): string
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $matches);

        foreach ($matches[1] as $name) {
            if (! array_key_exists($name, $params)) {
                throw new TemplateRenderException('MISSING_PARAMETER');
            }
        }

        return InboxMessage::substitute($text, $params);
    }

    /**
     * @return array{title: string, body: string}
     */
    public static function renderWithFallback(?NotificationTemplate $template, NotificationEvent $event, InboxMessage $message): array
    {
        $defaults = [
            'title' => $message->renderTitle($event->default_title),
            'body' => $message->renderBody($event->default_body),
        ];

        if ($template === null) {
            return $defaults;
        }

        // Revisión de código 2: un texto sin editar (igual al default) se arma
        // como en la 022, con su recorte, sin registrar fallos; solo un texto
        // editado por el staff puede fallar y caer al respaldo.
        try {
            return [
                'title' => $template->title === $event->default_title
                    ? $defaults['title']
                    : self::renderChecked($template->title, $event, $message->params, self::TITLE_MAX),
                'body' => $template->body === $event->default_body
                    ? $defaults['body']
                    : self::renderChecked($template->body, $event, $message->params, self::BODY_MAX),
            ];
        } catch (TemplateRenderException $exception) {
            SecurityEventLogger::log([], 'NOTIFICATION_TEMPLATE_RENDER_FAILED', 'FAILURE', 'El texto de un aviso de la bandeja no se pudo armar; se usó el texto por defecto.', null, [
                'event_code' => $event->code,
                'template_version' => $template->version,
                'reason' => $exception->reason,
            ]);

            return $defaults;
        }
    }

    /**
     * @param  array<string, string|int|float|null>  $params
     *
     * @throws TemplateRenderException
     */
    public static function renderChecked(string $text, NotificationEvent $event, array $params, int $max): string
    {
        if (self::validate($text, $event->variableNames()) !== []) {
            throw new TemplateRenderException('UNKNOWN_VARIABLE');
        }

        $rendered = self::render($text, $params);

        if ($rendered === '') {
            throw new TemplateRenderException('EMPTY');
        }

        if (mb_strlen($rendered) > $max) {
            throw new TemplateRenderException('TOO_LONG');
        }

        return $rendered;
    }
}
