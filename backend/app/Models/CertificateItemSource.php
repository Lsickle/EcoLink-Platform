<?php

namespace App\Models;

use Database\Factories\CertificateItemSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 021 (data-model §3, research R1 y R13): línea de distribución
 * confirmada (spec 020) que suma un residuo del certificado, con el ítem de
 * la solicitud. PK compuesta (certificate_item_id,
 * weight_distribution_line_id): se inserta y se consulta, no se actualiza
 * por Eloquent. Base de ECO-441.
 */
#[Fillable(['certificate_item_id', 'weight_distribution_line_id', 'waste_service_request_item_id', 'quantity_kg'])]
#[WithoutIncrementing]
#[WithoutTimestamps]
class CertificateItemSource extends Model
{
    /** @use HasFactory<CertificateItemSourceFactory> */
    use HasFactory;

    protected $primaryKey = null;

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CertificateItem::class, 'certificate_item_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(WeightDistributionLine::class, 'weight_distribution_line_id');
    }

    public function requestItem(): BelongsTo
    {
        return $this->belongsTo(WasteServiceRequestItem::class, 'waste_service_request_item_id');
    }
}
