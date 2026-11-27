<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 024 (data-model §2; FR-002, RN-NOT-152–155, RN-180): un evento de la
 * línea de tiempo de un correo (`notification_deliveries`, solo inserción).
 */
class MailNotificationDelivery extends Model
{
    public const TYPE_QUEUED = 'QUEUED';

    public const TYPE_ATTEMPT = 'ATTEMPT';

    public const TYPE_ACCEPTED = 'ACCEPTED';

    public const TYPE_FAILED = 'FAILED';

    public $timestamps = false;

    protected $table = 'notification_deliveries';

    /** @var list<string> */
    protected $fillable = ['notification_id', 'event_type', 'attempt', 'occurred_at', 'external_message_id', 'error_message'];

    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(MailNotification::class, 'notification_id');
    }
}
