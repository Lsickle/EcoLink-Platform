<?php

namespace App\Models;

use Database\Factories\CertificateDeliveryEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 021 (data-model §4, research R6, FR-014, FR-015): evento de la
 * entrega por el Subgestor (habilitar, retener, pedir corrección) o la
 * respuesta del gestor a una corrección. La nota (obligatoria salvo en
 * ENABLED) puede traer datos personales: nunca va a la metadata de la
 * auditoría. Solo inserción.
 */
#[Fillable(['certificate_id', 'event_type', 'note', 'user_id', 'organization_id'])]
class CertificateDeliveryEvent extends Model
{
    /** @use HasFactory<CertificateDeliveryEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const ENABLED = 'ENABLED';

    public const RETAINED = 'RETAINED';

    public const CORRECTION_REQUESTED = 'CORRECTION_REQUESTED';

    public const CORRECTION_ANSWERED = 'CORRECTION_ANSWERED';

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
