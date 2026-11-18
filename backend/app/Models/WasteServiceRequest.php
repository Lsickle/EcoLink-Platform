<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteServiceRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (Módulo Solicitudes de Servicio, cabecera): waste_service_requests
// -- solicitud operativa de recolección/disposición del Generador
// (`organization_id`).
//
// DESTINATARIO (2026-08-18): `counterparty_organization_id` (con quién tiene la
// relación comercial el Generador -- Gestor o Subgestor) y
// `gestor_organization_id` (quién finalmente trata). Antes el destino se fijaba
// POR ÍTEM y una solicitud podía dirigirse a VARIOS Gestores a la vez (`D-S01`,
// REEMPLAZADA por decisión del usuario): sin un destinatario único no había a
// quién notificar ni quién fuera dueño del siguiente paso. Ver la migración
// `2026_08_18_000001_add_counterparty_to_waste_service_requests_table`.
//
// `service_status_id`
// (D-S02) es el estado agregado de la solicitud completa -- la regla de
// agregado cabecera<->ítems de D-S01 (una solicitud solo pasa a Approved
// cuando TODOS sus ítems tienen aprobación vigente) es responsabilidad de
// una futura capa de orquestación (D-S27), NO de este modelo ni del motor
// de Workflow genérico.
//
// `service_status_id`/`cancellation_reason_id`/`cancelled_by`/`created_by`/
// `updated_by` se retiran deliberadamente del $fillable, mismo criterio que
// `Waste::status` -- estas columnas reflejan el estado del ciclo de vida de
// la solicitud y solo deben cambiar vía las futuras transiciones de
// workflow dedicadas (siguiente tarea), nunca vía mass-assignment directo
// de un store()/update() genérico.
#[Fillable([
    'tenant_organization_id', 'organization_id', 'branch_id', 'request_code',
    'counterparty_organization_id', 'gestor_organization_id',
    'requested_at', 'requested_collection_date', 'estimated_ready_date',
    'scheduled_collection_date', 'estimated_total_weight', 'estimated_total_volume',
    'measurement_unit_id', 'packaging_type', 'requires_lift_platform', 'requires_audit',
    'requires_photo_record', 'requires_container_return', 'estimated_height',
    'estimated_width', 'estimated_length', 'observations', 'request_source',
    'priority', 'requested_by', 'is_active', 'metadata',
    // Spec 011 (FR-029): editable solo en Borrador (lo controla el controller).
    'is_exclusive_service',
])]
class WasteServiceRequest extends Model
{
    /** @use HasFactory<WasteServiceRequestFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'requested_collection_date' => 'date',
            'estimated_ready_date' => 'date',
            'scheduled_collection_date' => 'datetime',
            'estimated_total_weight' => 'decimal:2',
            'estimated_total_volume' => 'decimal:2',
            'requires_lift_platform' => 'boolean',
            'requires_audit' => 'boolean',
            'requires_photo_record' => 'boolean',
            'requires_container_return' => 'boolean',
            'estimated_height' => 'decimal:2',
            'estimated_width' => 'decimal:2',
            'estimated_length' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'is_active' => 'boolean',
            'metadata' => 'array',
            'is_exclusive_service' => 'boolean',
            'intermediary_decided_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** Spec 012 (FR-014, research R2): tipos de flujo, fijados al enviar. */
    public const FLOW_DIRECT = 'DIRECT';

    public const FLOW_CHAIN = 'CHAIN';

    public const FLOW_DELEGATED = 'DELEGATED';

    /**
     * Spec 012 (FR-014, research R2): el flujo con la regla de la spec 011,
     * calculado en el momento. Lo usa `submit()` para FIJARLO; después se
     * lee de `flow_type` (no cambia aunque cambie una evaluación).
     *   - sin destinatario o destinatario = Gestor: directo;
     *   - todos los residuos evaluados por delegación del destinatario: delegada;
     *   - si no: cadena.
     */
    public function computeFlowType(): string
    {
        if ($this->counterparty_organization_id === null
            || $this->gestor_organization_id === null
            || $this->counterparty_organization_id === $this->gestor_organization_id) {
            return self::FLOW_DIRECT;
        }

        return $this->isFullyDelegatedToCounterparty() ? self::FLOW_DELEGATED : self::FLOW_CHAIN;
    }

    /** Spec 012: el flujo fijado al enviar o, en filas sin él (factories, Borrador), el calculado. */
    public function effectiveFlowType(): string
    {
        return $this->flow_type ?? $this->computeFlowType();
    }

    /**
     * Spec 012 (FR-013, research R2): la organización a la que le toca
     * programar la solicitud.
     *   - directo: el Gestor;
     *   - cadena y delegada: el Subgestor destinatario;
     *   - filas viejas sin destinatario: el Gestor de la evaluación de sus
     *     ítems si es uno solo (si hay varios, NULL: rige la titularidad por
     *     ítem, ver `SchedulingAuthorization`).
     */
    public function schedulingOrganizationId(): ?int
    {
        if ($this->counterparty_organization_id === null) {
            return $this->legacyEvaluatorOrganizationId();
        }

        return $this->effectiveFlowType() === self::FLOW_DIRECT
            ? ($this->gestor_organization_id ?? $this->counterparty_organization_id)
            : $this->counterparty_organization_id;
    }

    /**
     * Spec 012 (US2, FR-008): solicitudes con al menos un residuo ACCEPTED
     * que todavía no está en una recolección activa. Es el criterio único
     * de "por programar" (`pending-items` y, hallazgo D 2026-11-10 de 012b,
     * `pending_requests_count` de la revisión de ubicaciones).
     */
    public function scopeWithUnscheduledItems(Builder $query): Builder
    {
        return $query->whereHas('items', fn ($query) => $query
            ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
            // Spec 014 (FR-035): un residuo adicional retirado no vuelve a pendientes.
            ->whereNull('withdrawn_at')
            ->whereDoesntHave('activeTransportScheduleItem'));
    }

    /**
     * Spec 012 (FR-008, FR-013, research R2/R9): versión en consulta de
     * {@see self::schedulingOrganizationId()} para el listado de pendientes,
     * sobre columnas indexadas. Incluye la "Modalidad 3" (D3): el
     * transportador autorizado POR la organización a la que le toca.
     *
     * En el flujo directo destinatario = Gestor, así que en las filas con
     * destinatario la organización que programa es siempre
     * `counterparty_organization_id`.
     */
    public function scopeSchedulableBy(Builder $query, int $organizationId): Builder
    {
        $authorizingOrganizations = GestorCarrierAuthorization::query()
            ->where('carrier_organization_id', $organizationId)
            ->where('is_active', true)
            ->select('gestor_organization_id');

        return $query->where(function (Builder $query) use ($organizationId, $authorizingOrganizations) {
            $query->where(fn (Builder $query) => $query
                ->whereNotNull('counterparty_organization_id')
                ->where(fn (Builder $query) => $query
                    ->where('counterparty_organization_id', $organizationId)
                    ->orWhereIn('counterparty_organization_id', $authorizingOrganizations)))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('counterparty_organization_id')
                    ->whereHas('items.wasteTreatmentApproval', fn ($query) => $query->where(fn ($query) => $query
                        ->where('organization_id', $organizationId)
                        ->orWhereIn('organization_id', clone $authorizingOrganizations))));
        });
    }

    public const SCHEDULING_UNSCHEDULED = 'UNSCHEDULED';

    public const SCHEDULING_PARTIAL = 'PARTIAL';

    public const SCHEDULING_SCHEDULED = 'SCHEDULED';

    /**
     * Spec 012 (FR-007, data-model.md): conteos para el estado de
     * programación, en la misma consulta (subconsultas sobre el índice
     * parcial de `transport_schedule_items`).
     */
    public function scopeWithSchedulingCounts(Builder $query): Builder
    {
        return $query->withCount([
            // Spec 014 (FR-035): sin los residuos adicionales retirados.
            'items as accepted_items_count' => fn (Builder $query) => $query->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))->whereNull('withdrawn_at'),
            'items as unscheduled_items_count' => fn (Builder $query) => $query
                ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
                ->whereNull('withdrawn_at')
                ->whereDoesntHave('activeTransportScheduleItem'),
        ]);
    }

    /**
     * Spec 012 (FR-007): sobre los ítems ACEPTADOS, ninguno programado ->
     * `UNSCHEDULED`; algunos -> `PARTIAL`; todos -> `SCHEDULED`. NULL si la
     * solicitud no está Aprobada. Usa los conteos de
     * {@see self::scopeWithSchedulingCounts()} si vienen precalculados.
     */
    public function schedulingStatus(): ?string
    {
        $this->loadMissing('serviceStatus');

        if ($this->serviceStatus?->code !== 'APPROVED') {
            return null;
        }

        [$accepted, $unscheduled] = $this->schedulingCounts();

        return match (true) {
            $unscheduled === 0 && $accepted > 0 => self::SCHEDULING_SCHEDULED,
            $unscheduled < $accepted => self::SCHEDULING_PARTIAL,
            default => self::SCHEDULING_UNSCHEDULED,
        };
    }

    /** @return array{0: int, 1: int} [aceptados, aceptados sin programar] */
    public function schedulingCounts(): array
    {
        if (array_key_exists('unscheduled_items_count', $this->attributes) && array_key_exists('accepted_items_count', $this->attributes)) {
            return [(int) $this->attributes['accepted_items_count'], (int) $this->attributes['unscheduled_items_count']];
        }

        $accepted = $this->items()->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))->whereNull('withdrawn_at');

        return [(clone $accepted)->count(), $accepted->whereDoesntHave('activeTransportScheduleItem')->count()];
    }

    /** Spec 011 (FR-008): usuario del Subgestor que aprobó el primer paso. */
    public function intermediaryDecidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intermediary_decided_by');
    }

    /** Spec 011 (FR-008): quien tomó la decisión final (aprobación o rechazo). */
    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * La contraparte comercial del Generador: a quién se le notifica y quién
     * gestiona la solicitud. Gestor en la vía directa, Subgestor cuando
     * intermedió.
     */
    public function counterpartyOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'counterparty_organization_id');
    }

    /**
     * Quién finalmente trata el residuo. Igual a la contraparte en la vía
     * directa; distinto cuando hay un Subgestor de por medio.
     */
    public function gestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'gestor_organization_id');
    }

    public function serviceStatus(): BelongsTo
    {
        return $this->belongsTo(ServiceStatus::class);
    }

    public function measurementUnit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class);
    }

    public function cancellationReason(): BelongsTo
    {
        return $this->belongsTo(CancellationReason::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(WasteServiceRequestItem::class, 'service_request_id');
    }

    /**
     * Eje de aislamiento tenant-vs-platform-staff -- mismo criterio y misma
     * firma que `Waste::isAccessibleBy()`/`Branch::isAccessibleBy()`.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organization_id === $actor->tenant_organization_id;
    }

    /**
     * Spec 011 (R2, FR-004): hay dos pasos si el destinatario escogido no es el
     * Gestor que trata los residuos (un Subgestor en la cadena). Mismo criterio
     * que `UnloadRequest::requiresIntermediaryApproval()` (spec 009), sin
     * bandera guardada para que no se desincronice.
     */
    public function requiresIntermediaryApproval(): bool
    {
        return $this->counterparty_organization_id !== null
            && $this->gestor_organization_id !== null
            && $this->counterparty_organization_id !== $this->gestor_organization_id
            && ! $this->isFullyDelegatedToCounterparty();
    }

    /** Memoria de {@see self::isFullyDelegatedToCounterparty()} por instancia. */
    private ?bool $fullyDelegatedCache = null;

    /**
     * Spec 011 (decisión del usuario 2026-11-09): si TODOS los residuos de la
     * solicitud se evaluaron por DELEGACIÓN del Subgestor destinatario
     * (`delegated_by_organization_id`), el Gestor de referencia ya resolvió la
     * evaluación fuera de EcoLink y basta la aprobación del Subgestor: un solo
     * paso. Con al menos un residuo no delegado (reenviado), dos pasos.
     *
     * Los ítems no cambian después del Borrador (`update()` solo edita la
     * cabecera), así que se memoriza por instancia.
     */
    public function isFullyDelegatedToCounterparty(): bool
    {
        if ($this->counterparty_organization_id === null || $this->id === null) {
            return false;
        }

        // T035 (hallazgo 5): en el listado viene precalculado por
        // `scopeWithDecisionAggregates()`, sin consultas por fila.
        if (array_key_exists('non_delegated_items_count', $this->attributes)) {
            return (int) $this->attributes['items_count'] > 0 && (int) $this->attributes['non_delegated_items_count'] === 0;
        }

        return $this->fullyDelegatedCache ??= $this->items()->exists()
            && ! $this->items()
                ->where(fn (Builder $query) => $query
                    ->whereNull('waste_treatment_approval_id')
                    ->orWhereDoesntHave('wasteTreatmentApproval', fn ($query) => $query
                        ->where('delegated_by_organization_id', $this->counterparty_organization_id)))
                ->exists();
    }

    /**
     * Spec 011 (R2, FR-003/FR-004/FR-007): la organización que decide el paso
     * ACTUAL, o NULL si no hay nada que decidir.
     *   - SUBMITTED/UNDER_REVIEW en la cadena: el Subgestor (destinatario);
     *   - SUBMITTED/UNDER_REVIEW en directo: el Gestor;
     *   - INTERMEDIARY_APPROVED: el Gestor;
     *   - filas viejas sin destinatario: la organización de la evaluación de
     *     sus ítems si es una sola; si no, nadie.
     */
    public function pendingDeciderOrganizationId(): ?int
    {
        $this->loadMissing('serviceStatus');

        return match ($this->serviceStatus?->code) {
            // En directo destinatario = Gestor; en la delegada (un paso,
            // decisión 2026-11-09) y en el primer paso de la cadena, decide el
            // destinatario (Subgestor).
            'SUBMITTED', 'UNDER_REVIEW' => $this->counterparty_organization_id === null
                ? $this->legacyEvaluatorOrganizationId()
                : $this->counterparty_organization_id,
            'INTERMEDIARY_APPROVED' => $this->requiresIntermediaryApproval() ? $this->gestor_organization_id : null,
            default => null,
        };
    }

    /**
     * Spec 011 (R2): en una fila anterior al destinatario único (2026-08-18),
     * el Gestor de la evaluación de sus ítems, si todos comparten uno solo.
     */
    private function legacyEvaluatorOrganizationId(): ?int
    {
        // T035 (hallazgo 5): precalculado en el listado.
        if (array_key_exists('legacy_evaluator_count', $this->attributes)) {
            return (int) $this->attributes['legacy_evaluator_count'] === 1 ? (int) $this->attributes['legacy_evaluator_id'] : null;
        }

        $organizationIds = WasteTreatmentApproval::query()
            ->whereIn('id', $this->items()->whereNotNull('waste_treatment_approval_id')->select('waste_treatment_approval_id'))
            ->distinct()
            ->pluck('organization_id');

        return $organizationIds->count() === 1 ? (int) $organizationIds->first() : null;
    }

    /**
     * Spec 011 (research R3, FR-011/FR-012/FR-013): quién VE la solicitud.
     *   - platform staff y el Generador dueño: siempre;
     *   - nadie más ve un Borrador;
     *   - el destinatario, desde que se envía;
     *   - el Gestor de la cadena, solo desde que el Subgestor aprobó el primer
     *     paso (`intermediary_decided_at`); la conserva si después se rechaza
     *     o se cancela, pero NO al reabrirla: `reopen()` limpia
     *     `intermediary_decided_at` y el Borrador solo lo ve el dueño, así que
     *     deja de verla hasta que el Subgestor vuelva a aprobar;
     *   - en la delegada de un paso (decisión 2026-11-09) el Gestor de
     *     referencia no la ve nunca;
     *   - filas viejas sin destinatario: el Gestor de la evaluación de algún
     *     ítem (criterio anterior, D-S25).
     * Misma regla que el scope {@see self::scopeVisibleTo()}.
     */
    public function isVisibleTo(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->isVisibleToOrganization($actor->tenant_organization_id);
    }

    /**
     * Misma regla que {@see self::isVisibleTo()}, por organización (sin el
     * atajo de platform staff). La usa también Programación de Recolección
     * (T033, hallazgo 2) para la organización POR LA QUE se programa.
     */
    public function isVisibleToOrganization(?int $tenantId): bool
    {
        if ($tenantId === null) {
            return false;
        }

        if ($this->organization_id === $tenantId) {
            return true;
        }

        $this->loadMissing('serviceStatus');

        if ($this->serviceStatus?->code === 'DRAFT') {
            return false;
        }

        if ($this->counterparty_organization_id === null) {
            return $this->items()
                ->whereHas('wasteTreatmentApproval', fn ($query) => $query->where('organization_id', $tenantId))
                ->exists();
        }

        if ($this->counterparty_organization_id === $tenantId) {
            return true;
        }

        return $this->gestor_organization_id === $tenantId && $this->intermediary_decided_at !== null;
    }

    /**
     * Spec 011 (research R3): versión en consulta de {@see self::isVisibleTo()},
     * para `index()`. Usa columnas indexadas (`organization_id`,
     * `counterparty_organization_id`, `gestor_organization_id`).
     */
    /** Columnas que agrega {@see self::scopeWithDecisionAggregates()}; no se serializan. */
    public const DECISION_AGGREGATE_COLUMNS = ['items_count', 'non_delegated_items_count', 'legacy_evaluator_count', 'legacy_evaluator_id'];

    /**
     * Spec 011 (T035, hallazgo 5): precalcula en la consulta del listado lo
     * que necesitan `isFullyDelegatedToCounterparty()` y
     * `legacyEvaluatorOrganizationId()`, para no hacer consultas por fila.
     * Mismas reglas que esos métodos (ítems y evaluaciones sin borrar).
     */
    public function scopeWithDecisionAggregates(Builder $query): Builder
    {
        $evaluators = fn (string $aggregate) => WasteTreatmentApproval::query()
            ->join('waste_service_request_items', 'waste_service_request_items.waste_treatment_approval_id', '=', 'waste_treatment_approvals.id')
            ->whereColumn('waste_service_request_items.service_request_id', 'waste_service_requests.id')
            ->whereNull('waste_service_request_items.deleted_at')
            ->selectRaw($aggregate);

        return $query
            ->withCount([
                'items',
                'items as non_delegated_items_count' => fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->whereNull('waste_treatment_approval_id')
                    ->orWhereDoesntHave('wasteTreatmentApproval', fn ($query) => $query
                        ->whereColumn('waste_treatment_approvals.delegated_by_organization_id', 'waste_service_requests.counterparty_organization_id'))),
            ])
            ->addSelect([
                'legacy_evaluator_count' => $evaluators('count(distinct waste_treatment_approvals.organization_id)'),
                'legacy_evaluator_id' => $evaluators('min(waste_treatment_approvals.organization_id)'),
            ]);
    }

    /** Spec 017 (T026, aclaración 15): estados que ya no están "en curso". */
    public const NOT_IN_PROGRESS_STATUSES = ['COMPLETED', 'CANCELLED', 'REJECTED'];

    /** Spec 017 (T026): `status=in_progress` -- cualquier estado no final, Borradores incluidos. */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereHas('serviceStatus', fn (Builder $query) => $query->whereNotIn('code', self::NOT_IN_PROGRESS_STATUSES));
    }

    /** Spec 017 (T026, `own=1`): las propias del Generador (`organization_id`), no las de contraparte. */
    public function scopeOwnedBy(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Spec 017 (T017, research R4): solicitudes cuyo decisor pendiente es
     * `$organization` -- la regla de {@see self::pendingDeciderOrganizationId()}
     * en SQL (equivalencia probada en `ServiceRequestAwaitingTest`):
     *   - SUBMITTED/UNDER_REVIEW: el destinatario; en filas viejas sin
     *     destinatario, el único evaluador de sus ítems;
     *   - INTERMEDIARY_APPROVED: el Gestor, solo si hay dos pasos (destinatario
     *     distinto del Gestor y no todos los ítems delegados por el
     *     destinatario, {@see self::isFullyDelegatedToCounterparty()}).
     */
    public function scopeAwaitingDecisionBy(Builder $query, Organization $organization): Builder
    {
        $organizationId = $organization->id;
        $hasStatus = fn (array $codes) => fn (Builder $query) => $query->whereIn('code', $codes);

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->whereHas('serviceStatus', $hasStatus(['SUBMITTED', 'UNDER_REVIEW']))
                ->where(fn (Builder $query) => $query
                    ->where('counterparty_organization_id', $organizationId)
                    ->orWhere(fn (Builder $query) => $query
                        ->whereNull('counterparty_organization_id')
                        ->whereHas('items.wasteTreatmentApproval', fn (Builder $query) => $query->where('organization_id', $organizationId))
                        ->whereDoesntHave('items.wasteTreatmentApproval', fn (Builder $query) => $query->where('organization_id', '!=', $organizationId)))))
            ->orWhere(fn (Builder $query) => $query
                ->whereHas('serviceStatus', $hasStatus(['INTERMEDIARY_APPROVED']))
                ->where('gestor_organization_id', $organizationId)
                ->whereNotNull('counterparty_organization_id')
                ->whereColumn('counterparty_organization_id', '!=', 'gestor_organization_id')
                // No totalmente delegada: sin ítems, o con al menos uno sin
                // evaluación delegada por el destinatario.
                ->where(fn (Builder $query) => $query
                    ->whereDoesntHave('items')
                    ->orWhereHas('items', fn (Builder $query) => $query
                        ->whereNull('waste_treatment_approval_id')
                        ->orWhereDoesntHave('wasteTreatmentApproval', fn (Builder $query) => $query
                            ->whereColumn('waste_treatment_approvals.delegated_by_organization_id', 'waste_service_requests.counterparty_organization_id'))))));
    }

    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        if ($actor->isPlatformStaff()) {
            return $query;
        }

        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($tenantId) {
            $query->where('organization_id', $tenantId)
                ->orWhere(function (Builder $query) use ($tenantId) {
                    $query->whereHas('serviceStatus', fn ($query) => $query->where('code', '!=', 'DRAFT'))
                        ->where(function (Builder $query) use ($tenantId) {
                            $query->where('counterparty_organization_id', $tenantId)
                                ->orWhere(fn (Builder $query) => $query
                                    ->where('gestor_organization_id', $tenantId)
                                    ->whereNotNull('intermediary_decided_at'))
                                ->orWhere(fn (Builder $query) => $query
                                    ->whereNull('counterparty_organization_id')
                                    ->whereHas('items.wasteTreatmentApproval', fn ($query) => $query->where('organization_id', $tenantId)));
                        });
                });
        });
    }

    /**
     * Spec 011 (contracts/api.md): el frontend muestra "Aprobar/Rechazar
     * solicitud" según quién decide el paso actual. No va en `$appends`
     * global (mismo criterio que `UnloadRequest`): `index()`/`show()` lo
     * agregan con `append()`.
     */
    public function getPendingDeciderOrganizationIdAttribute(): ?int
    {
        return $this->pendingDeciderOrganizationId();
    }

    public function getRequiresIntermediaryApprovalAttribute(): bool
    {
        return $this->requiresIntermediaryApproval();
    }

    /**
     * Spec 011 (data-model.md, FR-024): en qué paso se rechazó. En la cadena,
     * sin aprobación del Subgestor lo rechazó el Subgestor (`INTERMEDIARY`); si
     * no, el último paso (`FINAL`). NULL si no está Rechazada.
     */
    public function getRejectedStepAttribute(): ?string
    {
        $this->loadMissing('serviceStatus');

        if ($this->serviceStatus?->code !== 'REJECTED') {
            return null;
        }

        return $this->requiresIntermediaryApproval() && $this->intermediary_decided_at === null ? 'INTERMEDIARY' : 'FINAL';
    }
}
