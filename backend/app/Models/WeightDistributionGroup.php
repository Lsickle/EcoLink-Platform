<?php

namespace App\Models;

use Database\Factories\WeightDistributionGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 020 (data-model §2, FR-001, research R4): base congelada de un grupo
 * tratamiento + gestor de la distribución: lo acordado en la conciliación
 * (AGREED, spec 019) o lo pesado en la báscula (SCALE, spec 015). Un trigger
 * impide modificarla o borrarla.
 */
#[Fillable(['weight_distribution_id', 'unload_reception_group_id', 'base_kg', 'base_source', 'conciliation_id'])]
class WeightDistributionGroup extends Model
{
    /** @use HasFactory<WeightDistributionGroupFactory> */
    use HasFactory;

    public const BASE_AGREED = 'AGREED';

    public const BASE_SCALE = 'SCALE';

    protected function casts(): array
    {
        return [
            'base_kg' => 'decimal:3',
        ];
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(WeightDistribution::class, 'weight_distribution_id');
    }

    public function receptionGroup(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroup::class, 'unload_reception_group_id');
    }

    public function conciliation(): BelongsTo
    {
        return $this->belongsTo(Conciliation::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WeightDistributionLine::class)->orderBy('id');
    }
}
