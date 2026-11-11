<?php

namespace App\Models;

use Database\Factories\ManifestLoadDeliveryRecipientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 013 (R5, FR-017): un destinatario de un envío y su resultado. Nace
 * QUEUED (o NO_EMAIL si no hay correo, US3-2/P8); el listener
 * `MarkManifestLoadRecipientSent` lo pasa a SENT y
 * `ManifestLoadSignedNotification::failed()` a FAILED. `error` guarda solo un
 * código genérico (criterio T033a de la spec 010).
 */
#[Fillable(['delivery_id', 'email', 'display_name', 'user_id', 'person_id', 'source', 'status', 'sent_at', 'failed_at', 'error'])]
class ManifestLoadDeliveryRecipient extends Model
{
    /** @use HasFactory<ManifestLoadDeliveryRecipientFactory> */
    use HasFactory;

    public const SOURCE_SIGNER = 'SIGNER';

    public const SOURCE_GENERATOR_LOGISTICA = 'GENERATOR_LOGISTICA';

    public const SOURCE_GENERATOR_ADMIN = 'GENERATOR_ADMIN';

    public const SOURCE_MANUAL = 'MANUAL';

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_SENT = 'SENT';

    public const STATUS_FAILED = 'FAILED';

    public const STATUS_NO_EMAIL = 'NO_EMAIL';

    public const ERROR_QUEUE_UNAVAILABLE = 'QUEUE_UNAVAILABLE';

    public const ERROR_MAIL_TRANSPORT = 'MAIL_TRANSPORT';

    public const ERROR_INTEGRITY_MISMATCH = 'INTEGRITY_MISMATCH';

    public const ERROR_UNKNOWN = 'UNKNOWN';

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(ManifestLoadDelivery::class, 'delivery_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
