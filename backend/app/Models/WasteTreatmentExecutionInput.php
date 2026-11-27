<?php

namespace App\Models;

use Database\Factories\WasteTreatmentExecutionInputFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 025 (data-model §3, research R1): un residuo distribuido (línea de
 * distribución de pesos confirmada) dentro de un tratamiento, con la cantidad
 * tratada en kg (FR-004, FR-005).
 */
#[Fillable(['waste_treatment_execution_id', 'weight_distribution_line_id', 'quantity_kg'])]
class WasteTreatmentExecutionInput extends Model
{
    /** @use HasFactory<WasteTreatmentExecutionInputFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['quantity_kg' => 'decimal:3'];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentExecution::class, 'waste_treatment_execution_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(WeightDistributionLine::class, 'weight_distribution_line_id');
    }
}
