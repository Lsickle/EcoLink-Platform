<?php

namespace App\Models;

use Database\Factories\WeightDistributionLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Spec 020 (data-model §3, research R1, R5 y R6, Clarification 15): una línea
 * de un grupo de la spec 015 (`unload_reception_group_items`), con el
 * generador, la sede y el residuo del servicio solicitado (denormalizados) y
 * su cantidad: la base certificable. `quantity_kg` es NULL mientras el
 * borrador tenga la celda vacía (FR-008); confirmar exige que ninguna lo esté.
 */
#[Fillable([
    'weight_distribution_id', 'weight_distribution_group_id', 'unload_reception_group_item_id',
    'generator_organization_id', 'generator_branch_id', 'waste_id', 'suggested_kg', 'quantity_kg',
])]
class WeightDistributionLine extends Model
{
    /** @use HasFactory<WeightDistributionLineFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'suggested_kg' => 'decimal:3',
            'quantity_kg' => 'decimal:3',
        ];
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(WeightDistribution::class, 'weight_distribution_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(WeightDistributionGroup::class, 'weight_distribution_group_id');
    }

    public function groupItem(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroupItem::class, 'unload_reception_group_item_id');
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'generator_organization_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'generator_branch_id');
    }

    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    /** Spec 025 (R1): entradas de tratamientos sobre esta línea. */
    public function treatmentInputs(): HasMany
    {
        return $this->hasMany(WasteTreatmentExecutionInput::class);
    }

    /** Spec 025 (FR-010): cierre de saldo, a lo sumo uno. */
    public function balanceClosure(): HasOne
    {
        return $this->hasOne(WasteTreatmentBalanceClosure::class);
    }
}
