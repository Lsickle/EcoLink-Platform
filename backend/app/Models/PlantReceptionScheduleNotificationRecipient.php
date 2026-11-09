<?php

namespace App\Models;

use Database\Factories\PlantReceptionScheduleNotificationRecipientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use PDOException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Spec 010 (research R3/R4, FR-017): un destinatario de un envío de
 * "Notificar agendamiento" y el resultado de su correo. Nace QUEUED; el
 * listener `MarkReceptionScheduleRecipientSent` lo pasa a SENT y
 * `ReceptionScheduleNotification::failed()` a FAILED.
 */
#[Fillable([
    'notification_id', 'email', 'user_id', 'source', 'status', 'sent_at', 'failed_at', 'error',
    // Spec 012 (R16): Generador para el que se armó el correo (UR agrupada).
    'recipient_organization_id',
])]
class PlantReceptionScheduleNotificationRecipient extends Model
{
    /** @use HasFactory<PlantReceptionScheduleNotificationRecipientFactory> */
    use HasFactory;

    /** Quien creó la solicitud, si es de la organización Generadora (R4.1). */
    public const SOURCE_CREATOR = 'CREATOR';

    public const SOURCE_LOGISTICS = 'LOGISTICS';

    public const SOURCE_ADMIN = 'ADMIN';

    public const SOURCE_DRIVER = 'DRIVER';

    /** Subgestor de la cadena (decisiones 10 y 14). */
    public const SOURCE_INTERMEDIARY = 'INTERMEDIARY';

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_SENT = 'SENT';

    public const STATUS_FAILED = 'FAILED';

    /**
     * Spec 010 (T033a, revisión de seguridad M1): `error` guarda SOLO uno de
     * estos códigos. El mensaje de la excepción puede traer el usuario SMTP,
     * el correo completo del destinatario o SQL de la cola; ese detalle va
     * únicamente a `report()`.
     */
    public const ERROR_TRANSPORT_AUTH = 'TRANSPORT_AUTH';

    public const ERROR_RECIPIENT_REJECTED = 'RECIPIENT_REJECTED';

    public const ERROR_QUEUE_UNAVAILABLE = 'QUEUE_UNAVAILABLE';

    public const ERROR_UNKNOWN = 'UNKNOWN';

    /** Texto que ve la planta para cada código. */
    public const ERROR_LABELS = [
        self::ERROR_TRANSPORT_AUTH => 'El servidor de correo rechazó la autenticación de la plataforma.',
        self::ERROR_RECIPIENT_REJECTED => 'El servidor de correo rechazó la dirección del destinatario.',
        self::ERROR_QUEUE_UNAVAILABLE => 'La cola de envío no estaba disponible.',
        self::ERROR_UNKNOWN => 'No se pudo enviar el correo.',
    ];

    /**
     * Clasifica un fallo de envío por tipo de excepción y código SMTP:
     *   - 530/534/535 (o autenticación de Symfony Mailer) -> TRANSPORT_AUTH;
     *   - 550-554 y 450/451/452 sobre el destinatario -> RECIPIENT_REJECTED;
     *   - errores de base de datos o de conexión de la cola -> QUEUE_UNAVAILABLE;
     *   - lo demás -> `$fallback`.
     */
    public static function errorCodeFor(Throwable $exception, string $fallback = self::ERROR_UNKNOWN): string
    {
        if ($exception instanceof QueryException || $exception instanceof PDOException) {
            return self::ERROR_QUEUE_UNAVAILABLE;
        }

        if ($exception instanceof TransportExceptionInterface) {
            $code = (int) $exception->getCode();

            if (in_array($code, [530, 534, 535], true) || str_contains(mb_strtolower($exception->getMessage()), 'authenticate')) {
                return self::ERROR_TRANSPORT_AUTH;
            }

            if (in_array($code, [450, 451, 452, 550, 551, 552, 553, 554], true)) {
                return self::ERROR_RECIPIENT_REJECTED;
            }
        }

        return $fallback;
    }

    public static function errorLabel(?string $code): ?string
    {
        return $code === null ? null : (self::ERROR_LABELS[$code] ?? self::ERROR_LABELS[self::ERROR_UNKNOWN]);
    }

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(PlantReceptionScheduleNotification::class, 'notification_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Correo enmascarado ante la planta (spec 010, contracts/api.md).
     *
     * Primera letra, tres asteriscos y el dominio: a***@immetal.com.
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
