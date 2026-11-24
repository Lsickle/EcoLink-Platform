<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WeightDistributionImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 020 (data-model §4, research R7): registro de una plantilla cargada.
 * Solo inserción (trigger): sin `updated_at`. El archivo no se guarda.
 */
#[Fillable([
    'weight_distribution_id', 'uploaded_by', 'original_filename', 'file_sha256', 'status', 'error_count', 'errors',
])]
class WeightDistributionImport extends Model
{
    /** @use HasFactory<WeightDistributionImportFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    public const STATUS_ACCEPTED = 'ACCEPTED';

    public const STATUS_REJECTED = 'REJECTED';

    protected function casts(): array
    {
        return [
            'error_count' => 'integer',
            'errors' => 'array',
        ];
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(WeightDistribution::class, 'weight_distribution_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
