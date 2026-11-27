<?php

namespace App\Notifications\Inbox;

use InvalidArgumentException;

/**
 * Spec 022 (research R3 y R5; FR-002, FR-003): lo que una notificación de
 * negocio deja en la bandeja, ya resuelto y sin datos personales.
 *
 *   - `eventCode`: `notification_events.code` (data-model §3).
 *   - `params`: variables del texto del catálogo. Solo códigos o números
 *     del elemento, nombres de organizaciones y etiquetas cerradas; nunca
 *     nombres de personas, notas ni motivos (FR-002).
 *   - `href`: ruta relativa de la web (empieza por `/`, no por `//`, sin
 *     barras invertidas ni caracteres de control).
 *   - `eventKey`: clave determinista del evento (FR-003); si pasa de 200
 *     caracteres se acorta con su sha256.
 */
final readonly class InboxMessage
{
    public const TITLE_MAX = 200;

    public const BODY_MAX = 500;

    public const EVENT_KEY_MAX = 200;

    public string $eventKey;

    /**
     * @param  array<string, string|int|float|null>  $params
     */
    public function __construct(
        public string $eventCode,
        public array $params,
        public ?string $entityType,
        public ?string $entityUuid,
        public ?string $href,
        string $eventKey,
    ) {
        if ($href !== null && ! self::isSafeHref($href)) {
            throw new InvalidArgumentException('La ruta de la notificación debe ser relativa a la web.');
        }

        $eventKey = trim($eventKey);

        if ($eventKey === '') {
            throw new InvalidArgumentException('La notificación necesita una clave de evento.');
        }

        $this->eventKey = mb_strlen($eventKey) > self::EVENT_KEY_MAX
            ? mb_substr($eventKey, 0, self::EVENT_KEY_MAX - 65).':'.hash('sha256', $eventKey)
            : $eventKey;
    }

    public function renderTitle(string $template): string
    {
        return self::clamp($this->render($template), self::TITLE_MAX);
    }

    public function renderBody(string $template): string
    {
        return self::clamp($this->render($template), self::BODY_MAX);
    }

    private function render(string $template): string
    {
        return self::substitute($template, $this->params);
    }

    /**
     * Cada `{variable}` del texto por su parámetro, en una sola línea; sin
     * valor, vacía. Una sola pasada: un valor con llaves no se reinterpreta.
     * Spec 023: también la usa `TemplateRenderer` (mismo resultado que la 022).
     *
     * @param  array<string, string|int|float|null>  $params
     */
    public static function substitute(string $template, array $params): string
    {
        $rendered = preg_replace_callback('/\{([a-z_]+)\}/', function (array $match) use ($params): string {
            $value = $params[$match[1]] ?? '';

            return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        }, $template);

        return trim((string) preg_replace('/\s+/u', ' ', (string) $rendered));
    }

    private static function clamp(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    private static function isSafeHref(string $href): bool
    {
        return str_starts_with($href, '/')
            && ! str_starts_with($href, '//')
            && ! str_contains($href, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $href) === 0
            && mb_strlen($href) <= 300;
    }
}
