<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\UnloadRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (unload_requests, D-PRG-02) -- Fase 4 "Cita de Recepción en
// Planta". Ver docblock de la migración create_unload_requests_table para
// el detalle completo de las decisiones aplicadas (entity_type=TRANSPORT,
// service_modality explícita D-RCP-02, FKs nullable D-PRG-02).
//
// `unload_request_status_id`/`submitted_at`/`decided_by`/`decided_at`/
// `rejection_reason` (y `intermediary_decided_by/at`, spec 009) se retiran
// deliberadamente del $fillable -- mismo
// criterio que `TransportSchedule::transport_status_id`: solo deben cambiar
// vía `UnloadRequestWorkflowService::transition()`/
// `UnloadRequestController::approve()`/`reject()` (forceFill()), nunca vía
// mass-assignment directo de un input externo.
//
// Spec 009 (T044e, revisión de seguridad): tampoco se asignan en masa los
// campos que fija el servidor -- `tenant_organization_id`,
// `carrier_organization_id`, `service_modality`, `manifest_load_id`,
// `transport_schedule_id`, `created_by` y `updated_by`. Van con forceFill()
// en `UnloadRequestController::store()` y en `UnloadRequestAutomationService`.
#[Fillable([
    'request_number', 'receiving_branch_id', 'origin_branch_id',
    'target_organization_id', 'vehicle_id', 'transport_personnel_id',
    'assistant_personnel_id', 'estimated_arrival_at', 'priority',
    'transport_discrepancy_notes', 'is_active', 'metadata',
])]
class UnloadRequest extends Model
{
    /** @use HasFactory<UnloadRequestFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const MODALITY_COLLECTION = 'COLLECTION';

    /**
     * Spec 016 (aclaraciones 8, 22, 24 y 25; revisión de código): estados
     * finales de la UR -- Rechazada, Cerrada (externa), Recibida y Cancelada.
     * Una UR cerrada no se toca (ni líneas, ni cabecera, ni se cancela), no
     * recibe líneas nuevas y no cuenta para la unicidad "una UR abierta por
     * planta y recorrido". Única fuente en PHP: el trigger SQL de la
     * migración `2026_11_15_000004` repite la lista y apunta aquí.
     *
     * Revisión de código: unifica `CollectionRouteReassignment::
     * UNTOUCHED_UNLOAD_REQUEST_STATUSES` y la lista privada de
     * `UnloadRequestAutomationService`, que no tenía CANCELLED. No fue
     * intencional y no cambia el comportamiento: ese servicio solo consulta
     * UR con `is_active = true`, y una Cancelada siempre queda inactiva
     * (`UnloadRequestAutomationService::cancelUnloadRequest()`).
     *
     * @var list<string>
     */
    public const CLOSED_STATUSES = ['REJECTED', 'EXTERNAL_CLOSED', 'RECEIVED', 'CANCELLED'];

    /** Spec 016: ¿está la UR en un estado final? Requiere `unloadRequestStatus` cargado (o lo carga). */
    public function isClosed(): bool
    {
        return in_array($this->unloadRequestStatus?->code, self::CLOSED_STATUSES, true);
    }

    public const MODALITY_SELF_TRANSPORT = 'SELF_TRANSPORT';

    /** Spec 009 (decisión 14): lado que pide la cita (transportador y, en la US3, el Subgestor). */
    public const SIDE_REQUESTING = 'requesting';

    /** Spec 009 (decisión 14): lado que recibe (dueño de la sede receptora). */
    public const SIDE_RECEIVING = 'receiving';

    /**
     * Spec 009 (T044e): el Generador ve el primer paso con la organización
     * destinataria y la fecha, nunca con el usuario que lo aprobó. No va en
     * `$hidden` global (/code-review): otros módulos y el personal de EcoLink
     * lo siguen viendo; `UnloadRequestController` lo oculta en `index`/`show`
     * para quien no es personal de plataforma.
     */
    public const HIDDEN_FROM_TENANTS = ['intermediary_decided_by'];

    protected function casts(): array
    {
        return [
            'estimated_arrival_at' => 'datetime',
            'submitted_at' => 'datetime',
            'intermediary_decided_at' => 'datetime',
            'decided_at' => 'datetime',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function unloadRequestStatus(): BelongsTo
    {
        return $this->belongsTo(UnloadRequestStatus::class);
    }

    public function receivingBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'receiving_branch_id');
    }

    public function manifestLoad(): BelongsTo
    {
        return $this->belongsTo(ManifestLoad::class);
    }

    public function transportSchedule(): BelongsTo
    {
        return $this->belongsTo(TransportSchedule::class);
    }

    public function originBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    public function carrierOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'carrier_organization_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function transportPersonnel(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class);
    }

    /** Spec 009 (decisión 13, FR-014a): auxiliar opcional. */
    public function assistantPersonnel(): BelongsTo
    {
        return $this->belongsTo(TransportPersonnel::class, 'assistant_personnel_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Spec 009 (R1): destinatario escogido por el Generador (Gestor o
     * Subgestor). NULL en las solicitudes automáticas (D-PRG-13).
     */
    public function targetOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'target_organization_id');
    }

    /** Spec 009 (R3): quién aprobó el primer paso (Subgestor). */
    public function intermediaryDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intermediary_decided_by');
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
        return $this->hasMany(UnloadRequestItem::class);
    }

    /**
     * "Vigente" = la última `plant_reception_schedule` con `is_active=true`
     * para esta solicitud -- ver `plant_reception_schedules_active_unique`
     * (índice único parcial, garantiza como máximo UNA fila activa).
     */
    public function activeReceptionSchedule(): HasOne
    {
        return $this->hasOne(PlantReceptionSchedule::class)->where('is_active', true);
    }

    public function receptionSchedules(): HasMany
    {
        return $this->hasMany(PlantReceptionSchedule::class);
    }

    /**
     * Organización RECEPTORA (dueña de `receiving_branch_id`) -- el Gestor
     * que decide Aprobar/Rechazar la solicitud y coordina la cita.
     */
    public function receivingOrganizationId(): ?int
    {
        $this->loadMissing('receivingBranch');

        return $this->receivingBranch?->organization_id;
    }

    /**
     * Spec 010 (research R4): la organización "Generadora" de la solicitud es
     * la dueña de la sede de origen. En autotransporte coincide con el
     * transportador; en recolección es el Generador real. Si una fila vieja
     * no tiene sede de origen, en autotransporte se usa el transportador.
     */
    public function generatorOrganizationId(): ?int
    {
        $this->loadMissing('originBranch');

        return $this->originBranch?->organization_id
            ?? ($this->service_modality === self::MODALITY_SELF_TRANSPORT ? $this->carrier_organization_id : null);
    }

    /**
     * Eje de aislamiento: acceso DUAL NO simétrico, mismo criterio que
     * `ManifestLoad::isAccessibleBy()` -- AMBOS lados (transportador/
     * `carrier_organization_id` y receptor/`receivingOrganizationId()`)
     * pueden VER la solicitud; quién puede DECIDIR/gestionar cada acción
     * concreta vive en `UnloadRequestPolicy` (más fino que un simple
     * booleano de acceso).
     */
    public function isAccessibleBy(User $actor): bool
    {
        if ($actor->isPlatformStaff()
            || ($this->carrier_organization_id !== null && $this->carrier_organization_id === $actor->tenant_organization_id)) {
            return true;
        }

        // Spec 009 (T044c, FR-024): el destinatario y la receptora la ven
        // desde que se envía; el Borrador es solo del transportador.
        $this->loadMissing('unloadRequestStatus');

        if ($this->unloadRequestStatus?->code === 'DRAFT') {
            return false;
        }

        $receivingOrganizationId = $this->receivingOrganizationId();

        // Revisión de código spec 015 (hallazgo 5): la receptora y el
        // destinatario se resuelven antes que las líneas de los Generadores
        // (una consulta): mismo resultado (es un OR), sin N+1 en los listados
        // de la planta.
        if ($actor->tenant_organization_id !== null && (
            ($this->target_organization_id !== null && $this->target_organization_id === $actor->tenant_organization_id)
            || ($receivingOrganizationId !== null && $receivingOrganizationId === $actor->tenant_organization_id))) {
            return true;
        }

        // Revisión de seguridad 2026-11-09 (ALTO 1, D9/D10): en una UR de
        // recorrido el Generador NUNCA entra por la sede de origen de la
        // cabecera (vista completa, con la planta): solo por sus líneas
        // activas, con `UnloadRequestGeneratorView`.
        $generatorOrganizationId = $this->transport_route_id === null ? $this->generatorOrganizationId() : null;

        // Spec 012 (D4, research R16): en una UR agrupada de un recorrido,
        // cada Generador con alguna línea activa suya la ve (filtrada a lo
        // suyo por `UnloadRequestGeneratorView`). Generaliza la decisión 16 de
        // la spec 010: en las UR viejas no cambia nada.
        if ($actor->tenant_organization_id !== null && $this->transport_route_id !== null
            && in_array($actor->tenant_organization_id, $this->includedGeneratorOrganizationIds(), true)) {
            return true;
        }

        // Spec 009 (R14): también el destinatario escogido. T044d (F): guard
        // contra NULL === NULL en las comparaciones.
        // Spec 010 (decisión 16, T033f): también el Generador dueño de la sede
        // de origen (en recolección no es el transportador), SOLO para ver:
        // las acciones viven en `UnloadRequestPolicy` (transportador o
        // decisor) y en `PlantReceptionSchedulePolicy` (receptora).
        return $actor->tenant_organization_id !== null && (
            ($this->target_organization_id !== null && $this->target_organization_id === $actor->tenant_organization_id)
            || ($receivingOrganizationId !== null && $receivingOrganizationId === $actor->tenant_organization_id)
            || ($generatorOrganizationId !== null && $generatorOrganizationId === $actor->tenant_organization_id)
        );
    }

    /** Spec 017 (T026, aclaración 9): estados que ya no están "en curso" (APPROVED sí lo está). */
    public const NOT_IN_PROGRESS_STATUSES = ['RECEIVED', 'EXTERNAL_CLOSED', 'REJECTED', 'CANCELLED'];

    /** Spec 017 (T026): `status=in_progress` -- cualquier estado no final, Borradores incluidos. */
    public function scopeInProgress(Builder $query): void
    {
        $query->whereHas('unloadRequestStatus', fn ($query) => $query->whereNotIn('code', self::NOT_IN_PROGRESS_STATUSES));
    }

    /**
     * Spec 017 (T026, aclaración 14, `own=1`): las del Generador -- autotransporte
     * con su organización como transportador (spec 009 R5).
     */
    public function scopeOwnedBy(Builder $query, int $organizationId): void
    {
        $query->where('carrier_organization_id', $organizationId)->where('service_modality', self::MODALITY_SELF_TRANSPORT);
    }

    /**
     * Spec 017 (T018, research R4): solicitudes cuyo decisor pendiente es
     * `$organization` -- la regla de {@see self::pendingDeciderOrganizationId()}
     * en SQL (equivalencia probada en `UnloadRequestAwaitingTest`):
     *   - SUBMITTED de dos pasos (destinatario distinto del dueño de la sede
     *     receptora): el destinatario (Subgestor, spec 009);
     *   - SUBMITTED de un paso o INTERMEDIARY_APPROVED: el dueño de la sede receptora.
     */
    public function scopeAwaitingDecisionBy(Builder $query, Organization $organization): void
    {
        $organizationId = $organization->id;
        $hasStatus = fn (string $code) => fn ($query) => $query->where('code', $code);
        $twoStep = fn ($query) => $query
            ->whereNotNull('target_organization_id')
            ->whereNot(fn ($query) => $query->whereHas('receivingBranch', fn ($query) => $query->whereColumn('branches.organization_id', 'unload_requests.target_organization_id')));
        $plantOwnedBy = fn ($query) => $query->whereHas('receivingBranch', fn ($query) => $query->where('organization_id', $organizationId));

        $query->where(fn ($query) => $query
            ->where(fn ($query) => $query
                ->whereHas('unloadRequestStatus', $hasStatus('SUBMITTED'))
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $twoStep($query)->where('target_organization_id', $organizationId))
                    ->orWhere(fn ($query) => $query->whereNot(fn ($query) => $twoStep($query))->where($plantOwnedBy))))
            ->orWhere(fn ($query) => $query
                ->whereHas('unloadRequestStatus', $hasStatus('INTERMEDIARY_APPROVED'))
                ->where($plantOwnedBy)));
    }

    /**
     * `isAccessibleBy()` en SQL (la usan `UnloadRequestController::index()`
     * y, revisión de código spec 015 hallazgo 4, los listados de la planta en
     * `UnloadReceptionController`, para paginar solo lo visible).
     *
     * Hallazgo ALTO (especialista-seguridad, 2026-07-20): un actor con
     * `tenant_organization_id=NULL` no compara contra NULL
     * (`carrier_organization_id` es NULLABLE): lista vacía.
     */
    public function scopeAccessibleBy(Builder $query, User $actor): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        if ($actor->tenant_organization_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $organizationId = $actor->tenant_organization_id;

        $query->where(function ($query) use ($organizationId) {
            $query->where('carrier_organization_id', $organizationId)
                // Spec 009 (R14, FR-024): también el destinatario escogido por
                // el Generador y la receptora, pero solo desde que se envía
                // (T044c): el Borrador es del transportador.
                ->orWhere(fn ($query) => $query
                    ->whereHas('unloadRequestStatus', fn ($query) => $query->where('code', '!=', 'DRAFT'))
                    ->where(fn ($query) => $query
                        ->where('target_organization_id', $organizationId)
                        ->orWhereHas('receivingBranch', fn ($query) => $query->where('organization_id', $organizationId))
                        // Spec 010 (decisión 16, T033f): el Generador dueño de
                        // la sede de origen (recolección), en solo lectura.
                        // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en
                        // una UR de recorrido (ahí va por sus líneas).
                        ->orWhere(fn ($query) => $query
                            ->whereNull('transport_route_id')
                            ->whereHas('originBranch', fn ($query) => $query->where('organization_id', $organizationId)))
                        // Spec 012 (D4, R16): cada Generador con una línea
                        // activa suya en una UR agrupada de un recorrido.
                        ->orWhere(fn ($query) => $query
                            ->whereNotNull('transport_route_id')
                            ->whereHas('items', fn ($query) => $query
                                ->where('is_active', true)
                                ->where('generator_organization_id', $organizationId)))));
        });
    }

    /** Spec 012 (R5): la Solicitud de Descargue la creó un recorrido (una por planta). */
    public function transportRoute(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class);
    }

    /** @var list<int>|null */
    private ?array $includedGeneratorsCache = null;

    /**
     * Spec 012 (D4, research R16): los Generadores con alguna línea ACTIVA en
     * la solicitud (`unload_request_items.generator_organization_id`,
     * denormalizado e inmutable al crear la línea).
     *
     * @return list<int>
     */
    public function includedGeneratorOrganizationIds(): array
    {
        return $this->includedGeneratorsCache ??= UnloadRequestItem::query()
            ->where('unload_request_id', $this->id)
            ->where('is_active', true)
            ->whereNotNull('generator_organization_id')
            ->distinct()
            ->pluck('generator_organization_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Revisión de seguridad 2026-11-09 (ALTO 1): TODOS los Generadores que
     * tuvieron alguna línea en la UR, incluidas las inactivas y las borradas.
     * Solo para avisar (el correo de cita cancelada); el acceso sigue siendo
     * por líneas activas (`includedGeneratorOrganizationIds()`, R16).
     *
     * @return list<int>
     */
    public function allGeneratorOrganizationIds(): array
    {
        return UnloadRequestItem::withTrashed()
            ->where('unload_request_id', $this->id)
            ->whereNotNull('generator_organization_id')
            ->distinct()
            ->pluck('generator_organization_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Spec 022 (T022 H1, Clarification 19): organizaciones que participan en
     * la solicitud y pueden recibir en la bandeja un aviso enviado por
     * dirección de correo: transportador, destinatario (Subgestor), planta
     * receptora y Generadores (en una UR de recorrido, todos los que tuvieron
     * línea, como el correo de la cancelación; si no, el dueño de la sede de
     * origen). Mismas partes que `isAccessibleBy()`.
     *
     * @return list<int>
     */
    public function participatingOrganizationIds(): array
    {
        $generatorIds = $this->transport_route_id === null ? [$this->generatorOrganizationId()] : $this->allGeneratorOrganizationIds();

        return collect([$this->carrier_organization_id, $this->target_organization_id, $this->receivingOrganizationId(), ...$generatorIds])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Spec 012 (D4, research R16): la organización del actor si mira la UR
     * agrupada SOLO como Generador incluido (no transportador, receptora,
     * destinatario ni personal de EcoLink). Esa vista va con
     * `UnloadRequestGeneratorView`, armada desde cero. NULL en las UR viejas:
     * se comportan como hoy (spec 010, decisión 16).
     */
    public function generatorViewerOrganizationId(User $actor): ?int
    {
        $tenantId = $actor->tenant_organization_id;

        if ($actor->isPlatformStaff() || $tenantId === null || $this->transport_route_id === null) {
            return null;
        }

        if (in_array($tenantId, array_filter([$this->carrier_organization_id, $this->receivingOrganizationId(), $this->target_organization_id]), true)) {
            return null;
        }

        return in_array($tenantId, $this->includedGeneratorOrganizationIds(), true) ? $tenantId : null;
    }

    /**
     * Spec 012 (D9, D10, FR-018a): a este Generador no se le revela la planta
     * salvo que TODAS sus líneas (incluidas las inactivas y borradas) salgan
     * de solicitudes del flujo DIRECTO. Falla cerrado (revisión de seguridad
     * 2026-11-09, BAJO 6): `flow_type` NULL, una relación faltante o ninguna
     * línea suya cuentan como "no directo", igual que `effectiveFlowType()`.
     */
    public function isChainForGenerator(int $generatorOrganizationId): bool
    {
        $lines = UnloadRequestItem::withTrashed()
            ->where('unload_request_id', $this->id)
            ->where('generator_organization_id', $generatorOrganizationId);

        return ! (clone $lines)->exists() || $lines->notFromDirectFlow()->exists();
    }

    /**
     * Lado del actor frente a la cita de recepción -- distinto de
     * `isAccessibleBy()`, que solo dice quién la VE.
     *   - `receiving`: la organización dueña de la sede receptora; es la
     *     ÚNICA que opera la cita desde la spec 010 (decisión 1,
     *     `PlantReceptionSchedulePolicy`);
     *   - `requesting`: el transportador y, en la cadena (dos pasos), el
     *     Subgestor destinatario; solo ven la cita Programada, sin acciones
     *     (spec 010, decisión 10, que reemplaza la decisión 14 de la spec 009);
     *   - `null`: nadie más (platform staff no tiene lado propio).
     * Si transportador y receptora son la misma organización (Modalidad 1),
     * gana `receiving`.
     */
    public function receptionScheduleSideOf(User $actor): ?string
    {
        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null || $actor->isPlatformStaff()) {
            return null;
        }

        $receivingOrganizationId = $this->receivingOrganizationId();

        if ($receivingOrganizationId !== null && $receivingOrganizationId === $tenantId) {
            return self::SIDE_RECEIVING;
        }

        if ($this->carrier_organization_id !== null && $this->carrier_organization_id === $tenantId) {
            return self::SIDE_REQUESTING;
        }

        if ($this->requiresIntermediaryApproval() && $this->target_organization_id === $tenantId) {
            return self::SIDE_REQUESTING;
        }

        return null;
    }

    /**
     * Spec 009 (decisión 14): el actor es el Subgestor destinatario de una
     * solicitud de dos pasos (no el transportador).
     */
    public function isIntermediaryActor(User $actor): bool
    {
        return ! $actor->isPlatformStaff()
            && $this->requiresIntermediaryApproval()
            && $actor->tenant_organization_id !== null
            && $this->target_organization_id === $actor->tenant_organization_id
            && $this->carrier_organization_id !== $actor->tenant_organization_id;
    }

    /**
     * Spec 009 (R2, FR-020): hay dos pasos si el destinatario escogido no es
     * el dueño de la sede receptora (Subgestor que lleva a una sede de un
     * Gestor de su cadena). Sin bandera guardada, para que no se desincronice.
     */
    public function requiresIntermediaryApproval(): bool
    {
        return $this->target_organization_id !== null
            && $this->target_organization_id !== $this->receivingOrganizationId();
    }

    /**
     * Spec 009 (data-model.md, FR-019/FR-020/FR-021): la organización que
     * decide el paso ACTUAL, o NULL si no hay nada que decidir.
     *   - SUBMITTED con dos pasos: el destinatario (Subgestor);
     *   - SUBMITTED en un paso, o INTERMEDIARY_APPROVED: la receptora.
     */
    public function pendingDeciderOrganizationId(): ?int
    {
        $this->loadMissing('unloadRequestStatus');

        return match ($this->unloadRequestStatus?->code) {
            'SUBMITTED' => $this->requiresIntermediaryApproval()
                ? $this->target_organization_id
                : $this->receivingOrganizationId(),
            'INTERMEDIARY_APPROVED' => $this->receivingOrganizationId(),
            default => null,
        };
    }

    /**
     * Spec 009 (contracts/api.md): el frontend muestra Aprobar/Rechazar según
     * quién decide el paso actual. No va en `$appends` global: carga estado y
     * sede receptora, y las respuestas de otros módulos que serializan una
     * solicitud (programación, cita, manifiesto) no deben cambiar (FR-026,
     * FR-027). `UnloadRequestController::index()`/`show()` lo agregan con
     * `append()`.
     */
    public function getPendingDeciderOrganizationIdAttribute(): ?int
    {
        return $this->pendingDeciderOrganizationId();
    }
}
