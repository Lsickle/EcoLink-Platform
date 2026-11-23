<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\ConciliationProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 019 (data-model §2, research R1, R5 y R7): propuesta de cantidad de una
 * conciliación, con su motivo en texto libre (D-RCP-03) y sus evidencias en
 * `files` (`entity_type = CONCILIATION_PROPOSAL`).
 *
 * Solo inserción: la base solo deja responder una PENDING (ACCEPTED o
 * REJECTED). El estado y la respuesta los escribe el servicio con forceFill.
 */
#[Fillable([
    'conciliation_id', 'sequence', 'proposed_by_user_id', 'proposed_by_organization_id', 'quantity_kg', 'reason',
])]
class ConciliationProposal extends Model
{
    /** @use HasFactory<ConciliationProposalFactory> */
    use HasFactory, HasUuid;

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_ACCEPTED = 'ACCEPTED';

    public const STATUS_REJECTED = 'REJECTED';

    /** `files.entity_type` de las evidencias (research R7). */
    public const FILE_ENTITY_TYPE = 'CONCILIATION_PROPOSAL';

    /** `files.file_category` de las evidencias (data-model §3). */
    public const EVIDENCE_CATEGORY = 'CONCILIATION_EVIDENCE';

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'quantity_kg' => 'decimal:3',
            'responded_at' => 'datetime',
        ];
    }

    public function conciliation(): BelongsTo
    {
        return $this->belongsTo(Conciliation::class);
    }

    public function proposedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by_user_id');
    }

    public function proposedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'proposed_by_organization_id');
    }

    public function respondedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by_user_id');
    }

    public function respondedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'responded_by_organization_id');
    }

    /** Research R7: evidencias vigentes de la propuesta (`files`, polimórfico manual). */
    public function evidence(): HasMany
    {
        return $this->hasMany(File::class, 'entity_id')
            ->where('entity_type', self::FILE_ENTITY_TYPE)
            ->where('file_category', self::EVIDENCE_CATEGORY)
            ->where('is_active', true)
            ->orderBy('id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
