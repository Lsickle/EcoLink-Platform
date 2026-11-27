<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\TreatmentExecutionStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 025 (data-model §1, research R3, Clarification 4): catálogo de estados
 * de `waste_treatment_executions`, gobernado por el motor de Workflow
 * (`entity_type = TREATMENT_EXECUTION`). Mismo patrón que
 * `WeightDistributionStatus`; reemplaza los 7 estados de D-TRT-04.
 */
#[Fillable([
    'tenant_organization_id', 'code', 'name', 'description', 'sort_order',
    'is_initial', 'is_final', 'color_hex', 'icon', 'is_active', 'metadata',
])]
class TreatmentExecutionStatus extends Model
{
    /** @use HasFactory<TreatmentExecutionStatusFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const PENDING = 'PENDING';

    public const IN_PROGRESS = 'IN_PROGRESS';

    /** FR-008, RN-TRT-026: inmutable. */
    public const FINALIZED = 'FINALIZED';

    /** FR-008, RN-199: anulado con motivo. */
    public const CANCELLED = 'CANCELLED';

    public static function idFor(string $code): int
    {
        return self::query()->where('code', $code)->orderBy('id')->value('id')
            ?? throw new \LogicException("Catálogo treatment_execution_statuses sin el valor '{$code}' sembrado.");
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_initial' => 'boolean',
            'is_final' => 'boolean',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }
}
