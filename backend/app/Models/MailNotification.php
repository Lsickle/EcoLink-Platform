<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Policies\MailHistoryPolicy;
use Database\Factories\MailNotificationFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 024 (data-model §1; FR-001–FR-004, RN-NOT-128/130): un correo enviado
 * a UN destinatario (tabla canónica `notifications`, esquema-bd punto 10, con
 * forma reducida). Lo escribe solo `MailHistoryRecorder` (captura) y
 * `MailResender` (reenvío); el contenido es inmutable (trigger) y el estado
 * es la caché del último evento de `notification_deliveries`.
 *
 * `BUSINESS` = aviso de negocio (implementa `InboxNotification`): HTML y
 * texto tal como salieron, reenviable. `ACCOUNT` = cuenta y seguridad: solo
 * texto con los secretos enmascarados (FR-003), no reenviable (FR-009).
 */
#[UsePolicy(MailHistoryPolicy::class)]
class MailNotification extends Model
{
    /** @use HasFactory<MailNotificationFactory> */
    use HasFactory, HasUuid;

    public const NOT_FOUND_MESSAGE = 'No se encontró el correo.';

    public const CHANNEL_EMAIL = 'EMAIL';

    public const CATEGORY_BUSINESS = 'BUSINESS';

    public const CATEGORY_ACCOUNT = 'ACCOUNT';

    /** @var list<string> */
    public const CATEGORIES = [self::CATEGORY_BUSINESS, self::CATEGORY_ACCOUNT];

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_SENT = 'SENT';

    public const STATUS_FAILED = 'FAILED';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_QUEUED, self::STATUS_SENT, self::STATUS_FAILED];

    /** @var array<string, string> */
    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'En cola',
        self::STATUS_SENT => 'Enviado',
        self::STATUS_FAILED => 'Fallido',
    ];

    protected $table = 'notifications';

    /** @var list<string> */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MailNotificationDelivery::class, 'notification_id');
    }

    public function recipientUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id')->withTrashed();
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(NotificationEvent::class, 'notification_event_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_notification_id');
    }

    public function resends(): HasMany
    {
        return $this->hasMany(self::class, 'parent_notification_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function isBusiness(): bool
    {
        return $this->category === self::CATEGORY_BUSINESS;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
