<?php

namespace App\Services\MailHistory;

use App\Models\File;
use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\Contracts\DescribesMailHistory;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Contracts\MasksMailHistory;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Throwable;

/**
 * Spec 024 (research R1–R3; FR-001–FR-005, RN-NOT-128/152–155/157, RN-180):
 * escribe el historial de correos desde los eventos del framework, sin tocar
 * los puntos de envío.
 *
 *   - `MessageSending`: una entrada `notifications` por destinatario (To, Cc,
 *     Bcc), creada la primera vez con su evento QUEUED, y un ATTEMPT por
 *     intento. La clave (`mail_key`) sale del id de la notificación y la
 *     dirección: estable entre reintentos de la cola, así que el reintento
 *     suma un intento sobre la MISMA entrada. Viaja en `X-EcoLink-Mail-Id`.
 *   - `MessageSent`: ACCEPTED con el Message-ID del servidor; estado SENT.
 *   - `NotificationFailed` (canal mail, cada intento que lanza, en cola o
 *     síncrono): FAILED con el motivo. Si el correo ni siquiera llegó a
 *     armarse, crea la entrada sin contenido (se completa en el reintento).
 *   - `closeStale()`: intentos sin confirmación (proceso muerto, timeout).
 *
 * Nunca rompe un envío (FR-005, R2): todo pasa por `safely()`, en un
 * savepoint propio (una transacción de negocio abierta sigue viva) y con
 * cualquier error al log como `MAIL_HISTORY_WRITE_FAILED`.
 */
class MailHistoryRecorder
{
    public const HEADER = 'X-EcoLink-Mail-Id';

    /** Clave del `$data` del mailer con la entrada pre-creada de un reenvío. */
    public const RESEND_DATA_KEY = '__ecolink_mail_resend';

    public const TEXT_LIMIT = 65536;

    public const HTML_LIMIT = 262144;

    public const TRUNCATION_MARK = "\n[…contenido recortado en el historial]";

    public const STALE_MINUTES = 15;

    public const STALE_REASON = 'Sin confirmación del servidor de correo';

    public const QUEUE_STALE_MINUTES = 60;

    public const QUEUE_STALE_REASON = 'El envío no salió de la cola en 60 minutos';

    /** Revisión de seguridad M2: un correo de cuenta que no declara sus secretos no guarda el cuerpo. */
    public const UNDECLARED_BODY = 'Cuerpo no guardado: este tipo de correo no declara sus datos sensibles.';

    public const RECIPIENT_USER = 'USER';

    public const RECIPIENT_ORGANIZATION_EMAIL = 'ORGANIZATION_EMAIL';

    public const RECIPIENT_ADDRESS = 'ADDRESS';

    /** @var array<string, int|null> */
    private array $eventIds = [];

    public function messageSending(MessageSending $event): void
    {
        [$keys, $sendId] = rescue(fn () => $this->stampKeys($event->message, $event->data), [[], null], false);

        if ($keys === []) {
            return;
        }

        $this->safely('message_sending', function () use ($event, $keys, $sendId) {
            $notificationId = $event->data['__laravel_notification_id'] ?? null;
            $context = MailContext::get(is_string($notificationId) ? $notificationId : null);
            $notificationClass = is_string($event->data['__laravel_notification'] ?? null) ? $event->data['__laravel_notification'] : null;

            foreach ($keys as $key => $address) {
                $mail = MailNotification::query()->where('mail_key', $key)->lockForUpdate()->first();

                if ($mail === null) {
                    $mail = $this->create($key, $sendId, $address, $context, $notificationClass, $event->message);
                } elseif ($this->contentIsPending($mail)) {
                    $mail->forceFill($this->content($event->message, $context, $notificationClass))->save();
                }

                $this->attempt($mail);
            }
        });
    }

    public function messageSent(MessageSent $event): void
    {
        $this->safely('message_sent', function () use ($event) {
            $keys = array_keys(MailContext::pullMessage($event->message->getHeaders()->get(self::HEADER)?->getBodyAsString() ?? ''));
            $externalId = rescue(fn () => $event->sent->getMessageId(), null, false);

            foreach (MailNotification::query()->whereIn('mail_key', $keys)->lockForUpdate()->get() as $mail) {
                $mail->forceFill(['status' => MailNotification::STATUS_SENT, 'sent_at' => now()])->save();
                $this->delivery($mail, MailNotificationDelivery::TYPE_ACCEPTED, externalId: is_string($externalId) ? Str::limit($externalId, 255, '') : null);
            }
        });
    }

    public function notificationFailed(NotificationFailed $event): void
    {
        if ($event->channel !== 'mail' || ! is_string($event->notification->id ?? null)) {
            return;
        }

        $exception = $event->data['exception'] ?? null;
        $secrets = $event->notification instanceof MasksMailHistory ? rescue(fn () => $event->notification->mailSecrets(), [], false) : [];
        $reason = $exception instanceof Throwable ? self::reason($exception, $secrets) : 'Error desconocido al enviar el correo';
        $notificationId = $event->notification->id;

        $this->safely('notification_failed', function () use ($event, $notificationId, $reason) {
            $mails = MailNotification::query()->where('notification_send_id', $notificationId)->lockForUpdate()->get();

            if ($mails->isEmpty()) {
                // El correo ni siquiera llegó a armarse (p. ej. `toMail()` lanzó).
                foreach ($this->addressesOf($event->notifiable, $event->notification) as $address) {
                    $mail = $this->create(self::keyFor($notificationId, $address), $notificationId, $address, ['notification' => $event->notification, 'notifiable' => $event->notifiable], $event->notification::class, null);
                    $this->attempt($mail);
                    $mails->push($mail);
                }
            }

            foreach ($mails as $mail) {
                // Code review 2: un reintento que falló de nuevo antes de llegar a
                // `MessageSending` (estado FAILED del intento anterior) también
                // cuenta como intento.
                if ($mail->status === MailNotification::STATUS_FAILED) {
                    $this->attempt($mail);
                }

                if ($mail->status === MailNotification::STATUS_QUEUED) {
                    $this->fail($mail, $reason);
                }
            }
        });

        MailContext::forget($notificationId);
    }

    /** Fallo de un envío que no es una notificación (reenvío desde el historial). */
    public function failByKey(string $mailKey, Throwable|string $failure): void
    {
        $reason = $failure instanceof Throwable ? self::reason($failure) : Str::limit($failure, 500, '');

        $this->safely('fail_by_key', function () use ($mailKey, $reason) {
            $mail = MailNotification::query()->where('mail_key', $mailKey)->lockForUpdate()->first();

            if ($mail !== null && $mail->status === MailNotification::STATUS_QUEUED) {
                if ($mail->attempts === 0) {
                    $this->attempt($mail);
                }

                $this->fail($mail, $reason);
            }
        });
    }

    /**
     * Cierra como Fallido todo intento abierto sin confirmación de más de
     * `$minutes` y (code review 4) todo envío que no salió de la cola en
     * `QUEUE_STALE_MINUTES` (un reenvío cuyo job nunca corrió).
     */
    public function closeStale(int $minutes = self::STALE_MINUTES): int
    {
        return $this->closeWhere(fn ($query) => $query->where('attempts', '>', 0)->where('updated_at', '<', now()->subMinutes($minutes)), self::STALE_REASON)
            + $this->closeWhere(fn ($query) => $query->where('attempts', 0)->where('updated_at', '<', now()->subMinutes(self::QUEUE_STALE_MINUTES)), self::QUEUE_STALE_REASON);
    }

    private function closeWhere(\Closure $scope, string $reason): int
    {
        $closed = 0;

        MailNotification::query()
            ->where('status', MailNotification::STATUS_QUEUED)
            ->where($scope)
            ->orderBy('id')
            ->chunkById(500, function ($mails) use (&$closed, $reason) {
                foreach ($mails as $mail) {
                    $this->safely('close_stale', function () use ($mail, &$closed, $reason) {
                        $fresh = MailNotification::query()->whereKey($mail->id)->lockForUpdate()->first();

                        if ($fresh?->status === MailNotification::STATUS_QUEUED) {
                            $this->fail($fresh, $reason);
                            $closed++;
                        }
                    });
                }
            });

        return $closed;
    }

    public static function keyFor(string $sendId, string $address): string
    {
        return $sendId.':'.substr(hash('sha256', Str::lower($address)), 0, 16);
    }

    /**
     * Motivo legible del fallo: clase corta y mensaje, sin traza, sin el
     * usuario SMTP, sin secretos de URL y recortado (R1; revisión de la
     * spec 010 M1: el detalle completo va solo al log). B3: también sin los
     * secretos exactos de la notificación, si se conocen.
     *
     * @param  list<string>  $secrets
     */
    public static function reason(Throwable $exception, array $secrets = []): string
    {
        $message = preg_replace('/(username\s+)"[^"]*"/i', '$1"••••"', $exception->getMessage()) ?? '';
        $message = preg_replace('/(password\s*[=:]\s*)\S+/i', '$1••••', $message) ?? '';
        $message = SecretMasker::mask(trim(preg_replace('/\s+/u', ' ', $message) ?? ''), $secrets);

        // Code review 1: `Str::limit($v, 500, '…')` deja 501 caracteres y no cabe en varchar(500).
        return Str::limit(class_basename($exception).': '.$message, 499, '…');
    }

    /**
     * Calcula las claves de cada destinatario. La cabecera `X-EcoLink-Mail-Id`
     * lleva solo un id aleatorio del mensaje (code review 8: las claves derivan
     * de las direcciones, Bcc incluido); las claves quedan en `MailContext`.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, string>, 1: string|null} (mail_key => dirección, id del envío)
     */
    private function stampKeys(Email $email, array $data): array
    {
        $addresses = collect([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()])
            ->map(fn (Address $address) => Str::lower($address->getAddress()))
            ->unique()
            ->values();

        if ($addresses->isEmpty()) {
            return [[], null];
        }

        $resendKey = $data[self::RESEND_DATA_KEY] ?? null;
        $sendId = $data['__laravel_notification_id'] ?? null;
        $sendId = is_string($sendId) && $sendId !== '' ? Str::limit($sendId, 80, '') : 'mail-'.Str::uuid();

        $keys = is_string($resendKey)
            ? [$resendKey => $addresses->first()]
            : $addresses->mapWithKeys(fn (string $address) => [self::keyFor($sendId, $address) => $address])->all();

        $messageId = (string) Str::uuid();
        MailContext::rememberMessage($messageId, $keys);
        $email->getHeaders()->remove(self::HEADER);
        $email->getHeaders()->addTextHeader(self::HEADER, $messageId);

        return [$keys, is_string($resendKey) ? null : $sendId];
    }

    /**
     * @param  array{notification: object, notifiable: object}|null  $context
     */
    private function create(string $key, ?string $sendId, string $address, ?array $context, ?string $notificationClass, ?Email $email): MailNotification
    {
        [$userId, $organizationId, $recipientKind] = $this->recipientOf($address, $context);
        $content = $email === null
            ? $this->pendingContent($context, $notificationClass)
            : $this->content($email, $context, $notificationClass);

        $mail = MailNotification::query()->forceCreate([
            'mail_key' => $key,
            'notification_send_id' => $sendId,
            'channel' => MailNotification::CHANNEL_EMAIL,
            'recipient_user_id' => $userId,
            'recipient_email' => Str::limit($address, 255, ''),
            'recipient_kind' => $recipientKind,
            'organization_id' => $organizationId,
            'status' => MailNotification::STATUS_QUEUED,
            'attempts' => 0,
            ...$content,
        ]);

        $queuedAt = MailContext::jobQueuedAt();
        $this->delivery($mail, MailNotificationDelivery::TYPE_QUEUED, occurredAt: $queuedAt === null ? null : now()->setTimestamp($queuedAt));

        return $mail;
    }

    private function attempt(MailNotification $mail): void
    {
        $mail->forceFill(['status' => MailNotification::STATUS_QUEUED, 'attempts' => $mail->attempts + 1])->save();
        $this->delivery($mail, MailNotificationDelivery::TYPE_ATTEMPT);
    }

    private function fail(MailNotification $mail, string $reason): void
    {
        $mail->forceFill(['status' => MailNotification::STATUS_FAILED, 'failed_at' => now(), 'last_error' => $reason])->save();
        $this->delivery($mail, MailNotificationDelivery::TYPE_FAILED, error: $reason);
    }

    private function delivery(MailNotification $mail, string $type, ?string $externalId = null, ?string $error = null, mixed $occurredAt = null): void
    {
        MailNotificationDelivery::query()->create([
            'notification_id' => $mail->id,
            'event_type' => $type,
            'attempt' => $mail->attempts,
            'occurred_at' => $occurredAt ?? now(),
            'external_message_id' => $externalId,
            'error_message' => $error,
        ]);
    }

    private function contentIsPending(MailNotification $mail): bool
    {
        return $mail->subject === '' && $mail->text_body === '';
    }

    /**
     * Contenido tal como salió (R3): BUSINESS con HTML y texto; ACCOUNT solo
     * asunto y texto enmascarados, sin HTML.
     *
     * @param  array{notification: object, notifiable: object}|null  $context
     * @return array<string, mixed>
     */
    private function content(Email $email, ?array $context, ?string $notificationClass): array
    {
        $notification = $context['notification'] ?? null;
        [$category, $mailType, $eventId] = $this->classify($notification, $notificationClass);

        $subject = (string) $email->getSubject();
        $html = self::bodyString($email->getHtmlBody());
        $text = self::bodyString($email->getTextBody()) ?? ($html === null ? '' : trim(html_entity_decode(strip_tags($html))));

        if ($category === MailNotification::CATEGORY_ACCOUNT) {
            $declared = $notification instanceof MasksMailHistory;
            $secrets = $declared ? rescue(fn () => $notification->mailSecrets(), [], false) : [];
            $subject = SecretMasker::mask($subject, $secrets);
            $text = $declared ? SecretMasker::mask(trim(strip_tags($text)), $secrets) : self::UNDECLARED_BODY;
            $html = null;
        }

        return [
            'mail_type' => $mailType,
            'category' => $category,
            'notification_event_id' => $eventId,
            'subject' => Str::limit($subject, 255, ''),
            'text_body' => self::limit($text, self::TEXT_LIMIT),
            'html_body' => $html === null ? null : self::limit($html, self::HTML_LIMIT),
            'attachments' => $this->attachments($email, $notification),
        ];
    }

    /**
     * @param  array{notification: object, notifiable: object}|null  $context
     * @return array<string, mixed>
     */
    private function pendingContent(?array $context, ?string $notificationClass): array
    {
        [$category, $mailType, $eventId] = $this->classify($context['notification'] ?? null, $notificationClass);

        return [
            'mail_type' => $mailType,
            'category' => $category,
            'notification_event_id' => $eventId,
            'subject' => '',
            'text_body' => '',
            'html_body' => null,
            'attachments' => [],
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: int|null}
     */
    private function classify(?object $notification, ?string $notificationClass): array
    {
        $class = $notification === null ? $notificationClass : $notification::class;
        $isBusiness = $notification instanceof InboxNotification
            || ($notification === null && $class !== null && is_subclass_of($class, InboxNotification::class));

        if (! $isBusiness) {
            return [MailNotification::CATEGORY_ACCOUNT, MailTypes::forAccountClass($class), null];
        }

        $code = $notification instanceof InboxNotification ? rescue(fn () => $notification->toInbox()->eventCode, null, false) : null;
        $mailType = is_string($code) && $code !== '' ? Str::limit($code, 80, '') : MailTypes::fallbackForClass($class);

        return [MailNotification::CATEGORY_BUSINESS, $mailType, $this->eventId($mailType)];
    }

    private function eventId(string $code): ?int
    {
        if (! array_key_exists($code, $this->eventIds)) {
            $this->eventIds[$code] = NotificationEvent::query()->where('code', $code)->value('id');
        }

        return $this->eventIds[$code];
    }

    /**
     * Adjuntos: nombre, tipo, tamaño y SHA-256 (nunca el archivo); `file_id`
     * si coincide con un archivo que el punto de envío declara (R3).
     *
     * @return list<array{name: string, mime: string, size: int, sha256: string, file_id: int|null}>
     */
    private function attachments(Email $email, ?object $notification): array
    {
        // Las imágenes en línea (el logo, `MailLogo`) son parte del cuerpo, no adjuntos.
        $parts = array_values(array_filter($email->getAttachments(), fn (DataPart $part) => $part->getDisposition() !== 'inline'));

        if ($parts === []) {
            return [];
        }

        $candidates = $notification instanceof DescribesMailHistory
            ? File::query()->whereKey(rescue(fn () => $notification->mailHistoryFileIds(), [], false))->pluck('file_hash_sha256', 'id')->all()
            : [];

        return array_values(array_map(function (DataPart $part) use ($candidates) {
            $body = $part->getBody();
            $sha = hash('sha256', $body);
            $fileId = array_search($sha, $candidates, true);

            return [
                'name' => Str::limit((string) ($part->getFilename() ?? 'adjunto'), 255, ''),
                'mime' => $part->getMediaType().'/'.$part->getMediaSubtype(),
                'size' => strlen($body),
                'sha256' => $sha,
                'file_id' => $fileId === false ? null : (int) $fileId,
            ];
        }, $parts));
    }

    /**
     * Usuario y organización del destinatario (FR-001): el usuario notificado;
     * por dirección, la organización que declare el punto de envío, el usuario
     * con ese correo o la única organización con ese correo.
     *
     * @param  array{notification: object, notifiable: object}|null  $context
     * @return array{0: int|null, 1: int|null, 2: string}
     */
    private function recipientOf(string $address, ?array $context): array
    {
        $notifiable = $context['notifiable'] ?? null;
        $notification = $context['notification'] ?? null;

        if ($notifiable instanceof User && Str::lower((string) $notifiable->email) === $address) {
            return [$notifiable->id, $notifiable->tenant_organization_id ?? $notifiable->organization_id, self::RECIPIENT_USER];
        }

        $declared = $notification instanceof DescribesMailHistory ? rescue(fn () => $notification->mailHistoryOrganizationId($address), null, false) : null;
        $user = User::query()->whereRaw('LOWER(email) = ?', [$address])->first(['id', 'tenant_organization_id', 'organization_id']);

        if ($user !== null) {
            return [$user->id, $declared ?? $user->tenant_organization_id ?? $user->organization_id, self::RECIPIENT_USER];
        }

        if ($declared !== null) {
            return [null, $declared, self::RECIPIENT_ADDRESS];
        }

        $organizations = Organization::query()->whereRaw('LOWER(email) = ?', [$address])->limit(2)->pluck('id');

        return $organizations->count() === 1
            ? [null, $organizations->first(), self::RECIPIENT_ORGANIZATION_EMAIL]
            : [null, null, self::RECIPIENT_ADDRESS];
    }

    /**
     * @return list<string>
     */
    private function addressesOf(object $notifiable, object $notification): array
    {
        $route = $notifiable instanceof AnonymousNotifiable
            ? ($notifiable->routes['mail'] ?? null)
            : (method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('mail', $notification) : null);

        $addresses = is_array($route)
            ? array_map(fn ($value, $key) => is_string($key) ? $key : $value, $route, array_keys($route))
            : [$route];

        return collect($addresses)
            ->filter(fn ($address) => is_string($address) && $address !== '')
            ->map(fn (string $address) => Str::lower($address))
            ->unique()
            ->values()
            ->all();
    }

    private static function bodyString(mixed $body): ?string
    {
        if (is_resource($body)) {
            $contents = stream_get_contents($body);
            rewind($body);

            return $contents === false ? null : $contents;
        }

        return is_string($body) ? $body : null;
    }

    private static function limit(string $value, int $bytes): string
    {
        return strlen($value) <= $bytes ? $value : mb_strcut($value, 0, $bytes - strlen(self::TRUNCATION_MARK)).self::TRUNCATION_MARK;
    }

    private function safely(string $step, callable $write): void
    {
        try {
            DB::transaction(fn () => $write());
        } catch (Throwable $exception) {
            // B4: sin el mensaje (puede traer datos del correo); solo la clase y el SQLSTATE.
            Log::error('MAIL_HISTORY_WRITE_FAILED', [
                'step' => $step,
                'exception' => $exception::class,
                'sqlstate' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? (string) $exception->getCode()) : null,
            ]);
        }
    }
}
