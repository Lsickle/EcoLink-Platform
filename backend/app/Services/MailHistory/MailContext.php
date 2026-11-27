<?php

namespace App\Services\MailHistory;

/**
 * Spec 024 (research R1): contexto POR PROCESO entre los eventos del
 * framework de un mismo envío. `NotificationSending` deja la notificación y
 * su destinatario bajo el id de la notificación (el mismo que llega a
 * `MessageSending` en `__laravel_notification_id`, estable entre reintentos
 * de la cola porque viaja serializado en el job); `JobProcessing` deja cuándo
 * se encoló el job que corre (evento "en cola" de la línea de tiempo).
 *
 * Acotado a `MAX_ENTRIES`: un worker de larga vida nunca lo hace crecer sin
 * límite aunque un envío no llegue a su evento final.
 */
final class MailContext
{
    private const MAX_ENTRIES = 200;

    /** @var array<string, array{notification: object, notifiable: object}> */
    private static array $notifications = [];

    private static ?int $jobQueuedAt = null;

    /** @var array<string, array<string, string>> id aleatorio de la cabecera => (mail_key => dirección) */
    private static array $messages = [];

    public static function remember(string $notificationId, object $notification, object $notifiable): void
    {
        unset(self::$notifications[$notificationId]);
        self::$notifications[$notificationId] = ['notification' => $notification, 'notifiable' => $notifiable];

        if (count(self::$notifications) > self::MAX_ENTRIES) {
            array_shift(self::$notifications);
        }
    }

    /**
     * @return array{notification: object, notifiable: object}|null
     */
    public static function get(?string $notificationId): ?array
    {
        return $notificationId === null ? null : (self::$notifications[$notificationId] ?? null);
    }

    public static function forget(?string $notificationId): void
    {
        if ($notificationId !== null) {
            unset(self::$notifications[$notificationId]);
        }
    }

    /**
     * Code review 8: la cabecera `X-EcoLink-Mail-Id` lleva un id aleatorio por
     * mensaje; sus claves (derivadas de las direcciones, Bcc incluido) quedan
     * solo aquí, del lado del servidor, hasta `MessageSent`.
     *
     * @param  array<string, string>  $keys
     */
    public static function rememberMessage(string $messageId, array $keys): void
    {
        self::$messages[$messageId] = $keys;

        if (count(self::$messages) > self::MAX_ENTRIES) {
            array_shift(self::$messages);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function pullMessage(string $messageId): array
    {
        $keys = self::$messages[$messageId] ?? [];
        unset(self::$messages[$messageId]);

        return $keys;
    }

    public static function setJobQueuedAt(?int $timestamp): void
    {
        self::$jobQueuedAt = $timestamp;
    }

    public static function jobQueuedAt(): ?int
    {
        return self::$jobQueuedAt;
    }

    public static function flush(): void
    {
        self::$notifications = [];
        self::$messages = [];
        self::$jobQueuedAt = null;
    }
}
