<?php

namespace App\Models;

use Database\Factories\NotificationTemplateVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 023 (data-model §4, research R6; FR-013): instantánea de la
 * configuración de un aviso (texto, activación, criticidad, roles) tras cada
 * cambio. Solo inserción (trigger en la base).
 */
class NotificationTemplateVersion extends Model
{
    /** @use HasFactory<NotificationTemplateVersionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const REASON_MIGRATION = 'MIGRATION';

    public const REASON_EDIT = 'EDIT';

    public const REASON_RESTORE = 'RESTORE';

    /** @var list<string> */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_active' => 'boolean',
            'role_ids' => 'array',
            'restored_from_version' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(NotificationTemplate::class, 'notification_template_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
