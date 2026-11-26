<?php

namespace App\Models;

use Database\Factories\CertificateDownloadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 021 (data-model §5, FR-019, RN-136, RN-CER-016): cada descarga del
 * PDF con usuario, organización y fecha. Solo inserción.
 */
#[Fillable(['certificate_id', 'user_id', 'organization_id'])]
class CertificateDownload extends Model
{
    /** @use HasFactory<CertificateDownloadFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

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
