<?php

namespace App\Models;

use Database\Factories\CertificateVerificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 021 (data-model §5, research R9, FR-025, RN-CER-027/028,
 * Clarification 17): cada verificación pública con su resultado, sin IP ni
 * user agent; `certificate_id` nulo en NOT_FOUND. Solo inserción.
 */
#[Fillable(['certificate_id', 'result'])]
class CertificateVerification extends Model
{
    /** @use HasFactory<CertificateVerificationFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const RESULT_VALID = 'VALID';

    public const RESULT_REVOKED = 'REVOKED';

    public const RESULT_REPLACED = 'REPLACED';

    // Spec 029 (FR-009): EXPIRED ya no se responde; solo lo conservan filas históricas.

    public const RESULT_NOT_FOUND = 'NOT_FOUND';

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
}
