<?php

namespace App\Models;

use Database\Factories\UnloadReceptionGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 015 (data-model §2, decisión 1, research R2, R3 y R5): lo que va a
 * bordo para la planta del punto con un mismo tratamiento y gestor.
 *
 * Lo que arma `UnloadReceptionBuilder` (tratamiento, gestor, conteos y peso
 * cargado) va en $fillable. Lo declarado, lo recibido, la diferencia, la
 * tolerancia copiada (FR-012) y las marcas de conciliación y de pendiente de
 * descargue solo los escribe el servicio de recepción con forceFill.
 */
#[Fillable([
    'unload_reception_id', 'treatment_id', 'gestor_organization_id', 'waste_count', 'generator_count',
    'loaded_weight_kg', 'missing_weight_count',
])]
class UnloadReceptionGroup extends Model
{
    /** @use HasFactory<UnloadReceptionGroupFactory> */
    use HasFactory;

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'missing_weight_count' => 0,
        'remaining_kg' => '0.000',
        'requires_conciliation' => false,
        'pending_unload' => false,
    ];

    protected function casts(): array
    {
        return [
            'waste_count' => 'integer',
            'generator_count' => 'integer',
            'missing_weight_count' => 'integer',
            'loaded_weight_kg' => 'decimal:3',
            'declared_unload_kg' => 'decimal:3',
            'remaining_kg' => 'decimal:3',
            'received_weight_kg' => 'decimal:3',
            'discrepancy_kg' => 'decimal:3',
            'discrepancy_percentage' => 'decimal:2',
            'tolerance_percent' => 'decimal:2',
            'requires_conciliation' => 'boolean',
            'pending_unload' => 'boolean',
        ];
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(UnloadReception::class, 'unload_reception_id');
    }

    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    public function gestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'gestor_organization_id');
    }

    public function toleranceSourceOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tolerance_source_organization_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(UnloadReceptionGroupItem::class);
    }
}
