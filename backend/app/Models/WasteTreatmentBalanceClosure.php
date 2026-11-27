<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteTreatmentBalanceClosureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 025 (data-model §6, FR-010, Clarification 6): cierre del saldo de un
 * residuo distribuido con justificación (p. ej. merma por humedad). Una vez
 * por línea, solo inserción (trigger); no se revierte.
 */
#[Fillable(['weight_distribution_line_id', 'organization_id', 'quantity_kg', 'justification', 'closed_by'])]
class WasteTreatmentBalanceClosure extends Model
{
    /** @use HasFactory<WasteTreatmentBalanceClosureFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['quantity_kg' => 'decimal:3'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(WeightDistributionLine::class, 'weight_distribution_line_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
