<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\CertificateStatusFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 021 (data-model §0, research R6, D-WF-06): catálogo de estados de
 * `certificates`, gobernado por el motor de Workflow (`entity_type =
 * CERTIFICATE`). Mismo patrón que `WeightDistributionStatus` (spec 020).
 * La entrega por el Subgestor no es estado del catálogo (Clarification 7).
 */
#[Fillable([
    'tenant_organization_id', 'code', 'name', 'description', 'sort_order',
    'is_initial', 'is_final', 'color_hex', 'icon', 'is_active', 'metadata',
])]
class CertificateStatus extends Model
{
    /** @use HasFactory<CertificateStatusFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const DRAFT = 'DRAFT';

    public const ISSUED = 'ISSUED';

    public const REVOKED = 'REVOKED';

    /**
     * Id del estado por código, único punto que usan los servicios del
     * certificado y `CertificateWorkflowService`.
     */
    public static function idFor(string $code): int
    {
        return self::query()->where('code', $code)->orderBy('id')->value('id')
            ?? throw new \LogicException("Catálogo certificate_statuses sin el valor '{$code}' sembrado.");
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
