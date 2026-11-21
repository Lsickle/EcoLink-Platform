<?php

namespace App\Models;

use Database\Factories\GeneratorBulkImportItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 001 (data-model, research R1, R4): resultado de un grupo (Generador)
 * de una carga masiva. UNIQUE (carga, group_index): un grupo nunca se
 * registra dos veces al reanudar (R10.6).
 *
 * `legal_name` viene siempre del archivo, nunca de la base (FR-006).
 * `invited_email` se guarda normalizado y se expone enmascarado (contrato).
 * Sin columna de contraseña (FR-012, SC-003). Solo tiene `created_at`.
 */
#[Fillable([
    'generator_bulk_import_id', 'group_index', 'first_row', 'outcome', 'tax_id', 'legal_name',
    'organization_id', 'branches_created', 'invited_user_id', 'invited_username', 'invited_email',
    'error_message',
])]
class GeneratorBulkImportItem extends Model
{
    /** @use HasFactory<GeneratorBulkImportItemFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const OUTCOME_CREATED = 'CREATED';

    public const OUTCOME_LINKED_EXISTING = 'LINKED_EXISTING';

    public const OUTCOME_ERROR = 'ERROR';

    protected $attributes = [
        'branches_created' => 0,
    ];

    protected function casts(): array
    {
        return [
            'group_index' => 'integer',
            'first_row' => 'integer',
            'branches_created' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<GeneratorBulkImport, $this>
     */
    public function bulkImport(): BelongsTo
    {
        return $this->belongsTo(GeneratorBulkImport::class, 'generator_bulk_import_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function invitedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_user_id');
    }
}
