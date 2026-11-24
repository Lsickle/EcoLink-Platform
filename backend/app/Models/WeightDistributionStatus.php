<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WeightDistributionStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 020 (data-model §0, research R2, D-WF-06): catálogo de estados de
 * `weight_distributions`, gobernado por el motor de Workflow (`entity_type =
 * WEIGHT_DISTRIBUTION`). Mismo patrón que `ConciliationStatus` (spec 019).
 */
#[Fillable([
    'tenant_organization_id', 'code', 'name', 'description', 'sort_order',
    'is_initial', 'is_final', 'color_hex', 'icon', 'is_active', 'metadata',
])]
class WeightDistributionStatus extends Model
{
    /** @use HasFactory<WeightDistributionStatusFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const DRAFT = 'DRAFT';

    public const CONFIRMED = 'CONFIRMED';

    /** Spec 020 (data-model §6, FR-025): anulada; final. */
    public const ANNULLED = 'ANNULLED';

    /**
     * Id del estado por código, único punto que usan los servicios de la
     * distribución y `WeightDistributionWorkflowService`.
     */
    public static function idFor(string $code): int
    {
        return self::query()->where('code', $code)->orderBy('id')->value('id')
            ?? throw new \LogicException("Catálogo weight_distribution_statuses sin el valor '{$code}' sembrado.");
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
