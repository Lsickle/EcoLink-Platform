<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteEvaluationRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// esquema-bd: waste_evaluation_requests (spec 006, data-model.md). Una fila es
// un pedido de evaluación de un residuo dirigido a un destinatario (Gestor o
// Subgestor), SIN tratamiento (FR-002). El tratamiento lo asigna el Gestor
// destinatario; entonces se crea la `waste_treatment_approvals` existente y se
// enlaza aquí (`waste_treatment_approval_id`). Un reenvío Subgestor -> Gestor
// es una fila hija (`parent_request_id`).
//
// `status`, `declined_*`, `waste_treatment_approval_id` y `created_by` NO van
// en el Fillable: los fija siempre el servidor
// (`WasteEvaluationRequestController`), nunca el cliente.
#[Fillable([
    'waste_id', 'requested_by_organization_id', 'recipient_organization_id',
    'recipient_role', 'parent_request_id',
])]
class WasteEvaluationRequest extends Model
{
    /** @use HasFactory<WasteEvaluationRequestFactory> */
    use HasFactory, HasUuid;

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_FORWARDED = 'FORWARDED';

    public const STATUS_ASSIGNED = 'ASSIGNED';

    public const STATUS_DECLINED = 'DECLINED';

    /** Estados que cuentan como solicitud activa (FR-004, R4). */
    public const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_FORWARDED];

    /**
     * Motivo con el que se cierran solas las solicitudes vivas cuando se pide
     * corrección del residuo (spec 006, T029b A1). Se reutiliza DECLINED en
     * vez de un estado nuevo: ya es final, ya libera el UNIQUE y no cuenta
     * como trabajo activo; el motivo distingue el cierre automático.
     */
    public const CLOSED_BY_CORRECTION_REASON = 'Se pidió corrección del residuo';

    /**
     * Motivo con el que se cierra la hija viva de un reenvío cuando el
     * Subgestor registra una evaluación externa (delegada) sobre su raíz
     * (revisión de código, 2026-11-06).
     */
    public const CLOSED_BY_DELEGATION_REASON = 'El Subgestor registró una evaluación externa';

    public const ROLE_GESTOR = 'GESTOR';

    public const ROLE_SUBGESTOR = 'SUBGESTOR';

    protected function casts(): array
    {
        return [
            'declined_at' => 'datetime',
        ];
    }

    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'recipient_organization_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'requested_by_organization_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_request_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_request_id');
    }

    public function treatmentApproval(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentApproval::class, 'waste_treatment_approval_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function declinedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declined_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** El actor es de la organización destinataria (FR-006). */
    public function isRecipient(User $actor): bool
    {
        return $actor->tenant_organization_id !== null
            && $this->recipient_organization_id === $actor->tenant_organization_id;
    }

    /** El actor es de la organización que la pidió (el Generador, o el Subgestor en un reenvío). */
    public function isRequester(User $actor): bool
    {
        return $actor->tenant_organization_id !== null
            && $this->requested_by_organization_id === $actor->tenant_organization_id;
    }
}
