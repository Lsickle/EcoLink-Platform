<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteTreatmentExecutionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 025 (data-model §2, research R2, R3 y R6; CU-039, CU-040): un
 * tratamiento del gestor (`organization_id`) en una sede y un tratamiento del
 * catálogo, con su habilitación (`branch_treatment_id`). Registro único, sin
 * etapas (Clarification 2). Sus residuos son líneas de distribución de pesos
 * confirmadas (`inputs`, R1).
 *
 * Estado por el motor (`TreatmentWorkflowService`); `finalized_at` y
 * `cancelled_at` lo reflejan en la base (CHECK y triggers: finalizado y
 * anulado no cambian, FR-008). Lo escriben solo los servicios: estado,
 * código, versión, organización y trazas no están en `$fillable`.
 */
#[Fillable(['started_on', 'finished_on', 'method_applied', 'observations'])]
class WasteTreatmentExecution extends Model
{
    /** @use HasFactory<WasteTreatmentExecutionFactory> */
    use HasFactory, HasUuid;

    /** FR-017: mensaje del 404 idéntico (inexistente o ajeno). */
    public const NOT_FOUND_MESSAGE = 'El tratamiento no existe.';

    /** Entidad de `files` de las evidencias (FR-007). */
    public const FILE_ENTITY_TYPE = 'TREATMENT_EXECUTION';

    public const EVIDENCE_CATEGORY = 'TREATMENT_EVIDENCE';

    protected function casts(): array
    {
        return [
            'started_on' => 'date',
            'finished_on' => 'date',
            'finalized_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class)->withTrashed();
    }

    public function branchTreatment(): BelongsTo
    {
        return $this->belongsTo(BranchTreatment::class)->withTrashed();
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(TreatmentExecutionStatus::class, 'treatment_execution_status_id');
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(WasteTreatmentExecutionInput::class);
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(WasteTreatmentOutput::class);
    }

    public function evidences(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'waste_treatment_execution_files', 'waste_treatment_execution_id', 'file_id')
            ->withPivot(['uploaded_by', 'created_at']);
    }

    public function statusCode(): ?string
    {
        return $this->loadMissing('status')->status?->code;
    }

    public function isFinalized(): bool
    {
        return $this->finalized_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Pendiente o en proceso: se edita, se finaliza o se anula. */
    public function isEditable(): bool
    {
        return ! $this->isFinalized() && ! $this->isCancelled();
    }
}
