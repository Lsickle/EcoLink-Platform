<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ManifestLoadDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 013 (R5, FR-017, RN-180, RN-MAN-021): un envío del PDF firmado.
 * INITIAL lo crea la segunda firma; RESEND, el reenvío manual (P7).
 */
#[Fillable(['tenant_organization_id', 'manifest_load_id', 'kind', 'requested_by', 'requested_at'])]
class ManifestLoadDelivery extends Model
{
    /** @use HasFactory<ManifestLoadDeliveryFactory> */
    use HasFactory, HasUuid;

    public const KIND_INITIAL = 'INITIAL';

    public const KIND_RESEND = 'RESEND';

    protected function casts(): array
    {
        return ['requested_at' => 'datetime'];
    }

    public function manifestLoad(): BelongsTo
    {
        return $this->belongsTo(ManifestLoad::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(ManifestLoadDeliveryRecipient::class, 'delivery_id');
    }
}
