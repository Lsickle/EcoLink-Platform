<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ConciliationStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 019 (data-model §0, research R2, D-WF-06): catálogo de estados de
 * `conciliations`, gobernado por el motor de Workflow (`entity_type =
 * CONCILIATION`). Mismo patrón que `UnloadRequestStatus`/`ManifestStatus`.
 */
#[Fillable([
    'tenant_organization_id', 'code', 'name', 'description', 'sort_order',
    'is_initial', 'is_final', 'color_hex', 'icon', 'is_active', 'metadata',
])]
class ConciliationStatus extends Model
{
    /** @use HasFactory<ConciliationStatusFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const OPEN = 'OPEN';

    public const AGREED = 'AGREED';

    /**
     * Revisión de código (hallazgo 8): id del estado por código, único punto
     * que usan `ConciliationService` y `ConciliationWorkflowService`.
     */
    public static function idFor(string $code): int
    {
        return self::query()->where('code', $code)->orderBy('id')->value('id')
            ?? throw new \LogicException("Catálogo conciliation_statuses sin el valor '{$code}' sembrado.");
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
