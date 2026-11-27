<?php

namespace App\Models;

use Database\Factories\WasteTreatmentOutputFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 025 (data-model §4, FR-006, Clarification 8; RN-TRT-022/023):
 * subproducto o residuo resultante como registro descriptivo; no crea un
 * residuo del catálogo.
 */
#[Fillable(['waste_treatment_execution_id', 'kind', 'description', 'quantity', 'measurement_unit_id', 'destination'])]
class WasteTreatmentOutput extends Model
{
    /** @use HasFactory<WasteTreatmentOutputFactory> */
    use HasFactory;

    public const KIND_SUBPRODUCT = 'SUBPRODUCT';

    public const KIND_RESULTING_WASTE = 'RESULTING_WASTE';

    public const KINDS = [self::KIND_SUBPRODUCT, self::KIND_RESULTING_WASTE];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentExecution::class, 'waste_treatment_execution_id');
    }

    public function measurementUnit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class);
    }
}
