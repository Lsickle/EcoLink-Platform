<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Policies\CollectionRoutePolicy;
use App\Policies\ManifestLoadActorContext;
use App\Policies\ManifestLoadPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\ManifestLoadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (manifest_loads) + Módulo Manifiesto de Cargue, Fase 3 -- ver
// docblock de la migración create_manifest_loads_table para el detalle
// completo de las decisiones aplicadas. Gobernado por el motor de Workflow
// genérico (`entity_type=MANIFEST`).
//
// `manifest_status_id`/`generator_signed_at`/`driver_signed_at` se retiran
// deliberadamente del $fillable -- mismo criterio que
// `TransportSchedule::transport_status_id`: solo deben cambiar vía
// `ManifestLoadWorkflowService::transition()`/`ManifestLoadSignatureService::sign()`
// (forceFill()), nunca vía mass-assignment directo de un input externo.
//
// `generator_branch_id`/`carrier_organization_id`/`vehicle_id`/
// `transport_personnel_id` SÍ están en el $fillable -- se pueblan
// server-side desde `ManifestLoadController::store()` (derivados del
// `transport_schedule_id`), nunca aceptados independientes del payload del
// cliente (ver docblock del controller).
#[Fillable([
    'tenant_organization_id', 'manifest_number', 'transport_schedule_id',
    'generator_branch_id', 'carrier_organization_id', 'vehicle_id',
    'transport_personnel_id', 'load_date', 'load_started_at',
    'load_completed_at', 'declared_total_weight_kg', 'declared_total_volume_m3',
    'generator_signer_person_id', 'driver_signer_person_id', 'pdf_file_id',
    'observations', 'is_active', 'sync_status', 'device_captured_at',
    'offline_integrity_hash',
])]
class ManifestLoad extends Model
{
    /** @use HasFactory<ManifestLoadFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const STATUS_DRAFT = 'DRAFT';

    public const STATUS_GENERATED = 'GENERATED';

    public const STATUS_PARTIALLY_SIGNED = 'PARTIALLY_SIGNED';

    public const STATUS_SIGNED = 'SIGNED';

    public const STATUS_IN_TRANSIT = 'IN_TRANSIT';

    public const STATUS_CANCELLED = 'CANCELLED';

    /** Spec 013 (P2, RN-195). */
    public const STATUS_VOIDED = 'VOIDED';

    /**
     * Spec 013 (FR-010): versión de la plantilla del PDF. Spec 014 (FR-012):
     * v3 -- hora de llegada al punto y hora de generación, en hora de Bogotá.
     */
    public const TEMPLATE_VERSION = 'v3';

    /** Spec 013 (FR-021, R6): años de conservación desde la firma. */
    public const RETENTION_YEARS = 5;

    /** Zona en la que se calcula la conservación (R6). */
    public const RETENTION_TIMEZONE = 'America/Bogota';

    protected function casts(): array
    {
        return [
            'load_date' => 'date',
            'load_started_at' => 'datetime',
            'load_completed_at' => 'datetime',
            'declared_total_weight_kg' => 'decimal:3',
            'declared_total_volume_m3' => 'decimal:3',
            'generator_signed_at' => 'datetime',
            'driver_signed_at' => 'datetime',
            'device_captured_at' => 'datetime',
            'is_active' => 'boolean',
            // Spec 013: solo cambian por forceFill en los servicios (no van en $fillable).
            'version' => 'integer',
            'content_snapshot' => 'array',
            'collected_at' => 'datetime',
            'signed_at' => 'datetime',
            'retention_until' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function manifestStatus(): BelongsTo
    {
        return $this->belongsTo(ManifestStatus::class);
    }

    public function transportSchedule(): BelongsTo
    {
        return $this->belongsTo(TransportSchedule::class);
    }

    public function generatorBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'generator_branch_id');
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

    public function generatorSignerPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'generator_signer_person_id');
    }

    public function driverSignerPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'driver_signer_person_id');
    }

    public function pdfFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'pdf_file_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ManifestLoadItem::class);
    }

    /** Spec 013 (R3): una por rol, solo inserción (RN-MAN-017). */
    public function signatures(): HasMany
    {
        return $this->hasMany(ManifestLoadSignature::class);
    }

    /** Spec 013 (R5, RN-180): envíos del PDF firmado. */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ManifestLoadDelivery::class);
    }

    /** Spec 013 (FR-013): el manifiesto que reemplazó a este. */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_manifest_load_id');
    }

    /** Spec 013 (FR-013): el manifiesto anulado al que este reemplaza. */
    public function replaces(): HasOne
    {
        return $this->hasOne(self::class, 'replaced_by_manifest_load_id');
    }

    public function transportRouteStop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class);
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function statusCode(): ?string
    {
        $this->loadMissing('manifestStatus');

        return $this->manifestStatus?->code;
    }

    /** Spec 013 (RN-193, P11): firmado para transportar (Firmado o En tránsito). */
    public function isSignedForTransport(): bool
    {
        return in_array($this->statusCode(), [self::STATUS_SIGNED, self::STATUS_IN_TRANSIT], true);
    }

    /** Spec 013 (FR-021, R6): estado derivado, sin job ni estado de workflow. */
    public function retentionExpired(): bool
    {
        return $this->retention_until !== null
            && $this->retention_until->toDateString() < CarbonImmutable::now(self::RETENTION_TIMEZONE)->toDateString();
    }

    /**
     * RN-192 ("todo manifiesto debe tener transportador asignado"): ya
     * garantizado por `carrier_organization_id`/`vehicle_id`/
     * `transport_personnel_id` NOT NULL, derivados server-side del
     * `transport_schedule_id` al crear el manifiesto -- sin guarda adicional
     * necesaria aquí, la integridad referencial de la migración lo cubre.
     *
     * Eje de aislamiento: AMBOS lados de la operación pueden VER el
     * manifiesto -- el Gestor/actor que programó el transporte
     * (`carrier_organization_id`) y el Generador dueño de la
     * `waste_service_request` subyacente (`generator_branch_id.organization_id`,
     * equivalente a `transportSchedule.wasteServiceRequest.organization_id`
     * por construcción -- ver `ManifestLoadController::store()`, que exige
     * que `source_branch_id` de la programación sea la sede de la solicitud
     * de origen). Mismo criterio de acceso dual NO simétrico que
     * `ServiceRequestPolicy` (ver su docblock): solo el actor Gestor puede
     * crear/gestionar/transicionar, el Generador tiene solo lectura + firmar.
     *
     * Spec 013 (FR-019, research R7.1) amplía la lectura a:
     *   - la planta receptora: dueña de `transport_schedule.destination_branch_id`;
     *   - el Gestor de la cadena: `flow_type = CHAIN` y su
     *     `gestor_organization_id` (mismo criterio que
     *     `CollectionRoutePolicy::viewAsChainGestor`; en la delegada no).
     * Ningún otro Generador entra, aunque sea del mismo recorrido (SC-005).
     * `scopeAccessibleBy()` aplica la misma regla en SQL.
     */
    public function isAccessibleBy(User $actor): bool
    {
        $tenantId = $actor->tenant_organization_id;

        if ($actor->isPlatformStaff()) {
            return true;
        }

        if ($tenantId === null) {
            return false;
        }

        if ($this->carrier_organization_id === $tenantId || $this->generatorOrganizationId() === $tenantId) {
            return true;
        }

        $this->loadMissing(['transportSchedule.destinationBranch', 'transportSchedule.wasteServiceRequest']);
        $schedule = $this->transportSchedule;

        return $schedule?->destinationBranch?->organization_id === $tenantId
            || ($schedule?->wasteServiceRequest?->flow_type === WasteServiceRequest::FLOW_CHAIN
                && $schedule->wasteServiceRequest->gestor_organization_id === $tenantId);
    }

    /**
     * Spec 013 (FR-022, R6): conservación vencida -- con PDF o anulado y
     * `retention_until` anterior a hoy en Bogotá. Lo comparten el listado
     * `retention-expired` y la tarjeta de Inicio de la spec 017 (T030, SC-002).
     *
     * @param  Builder<ManifestLoad>  $query
     */
    public function scopeRetentionExpired(Builder $query): void
    {
        $query->whereNotNull('retention_until')
            ->where(fn (Builder $query) => $query->whereNotNull('pdf_file_id')->orWhereNotNull('voided_at'))
            ->where('retention_until', '<', CarbonImmutable::now(self::RETENTION_TIMEZONE)->toDateString());
    }

    /**
     * Spec 014 (US3, T037, R7): misma regla que
     * `ManifestLoadPolicy::withinAssignment()`, en SQL. Sin alcance por
     * asignación no filtra; con él, solo los manifiestos de paradas de los
     * recorridos donde la ficha del actor es conductor o auxiliar, y (T070)
     * los de sus programaciones sueltas.
     *
     * @param  Builder<ManifestLoad>  $query
     */
    public function scopeWithinAssignment(Builder $query, User $actor): void
    {
        if (! CollectionRoutePolicy::seesOnlyAssigned($actor)) {
            return;
        }

        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);

        if ($personnel === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $query) => $query
            ->whereIn('manifest_loads.transport_route_stop_id', TransportRouteStop::query()
                ->whereIn('transport_route_id', CollectionRoutePolicy::assignedRoutes($personnel)->select('transport_routes.id'))
                ->select('transport_route_stops.id'))
            // T070 (aclaración 34): sin parada, los de sus programaciones sueltas;
            // ya firmados, solo 30 días desde la firma (aclaración 27).
            ->orWhere(fn (Builder $query) => $query
                ->whereNull('manifest_loads.transport_route_stop_id')
                ->where(fn (Builder $query) => $query
                    ->whereNull('manifest_loads.signed_at')
                    ->orWhere('manifest_loads.signed_at', '>=', CollectionRoutePolicy::assignedFinishedCutoff()))
                ->whereIn('manifest_loads.transport_schedule_id', CollectionRoutePolicy::assignedLooseSchedules($personnel)->select('transport_schedules.id')))
            // Spec 016 (aclaración 7, R7): los que firmó como transportador en
            // un recorrido del que ya salió, con la misma ventana.
            ->orWhere(fn (Builder $query) => $query
                ->whereIn('manifest_loads.transport_route_stop_id', TransportRouteStop::query()
                    ->whereIn('transport_route_id', CollectionRoutePolicy::crewWindowRoutes((int) $personnel->organization_id)->select('transport_routes.id'))
                    ->select('transport_route_stops.id'))
                ->whereExists(fn ($sub) => $sub->selectRaw('1')->from('manifest_load_signatures')
                    ->whereColumn('manifest_load_signatures.manifest_load_id', 'manifest_loads.id')
                    ->where('manifest_load_signatures.signer_role', ManifestLoadSignature::ROLE_DRIVER)
                    ->whereNotNull('manifest_load_signatures.signer_capacity')
                    ->where('manifest_load_signatures.person_id', $personnel->person_id))));
    }

    /**
     * Spec 013 (R7.1): misma regla que `isAccessibleBy()`, en SQL.
     *
     * @param  Builder<ManifestLoad>  $query
     */
    public function scopeAccessibleBy(Builder $query, User $actor): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $query) use ($tenantId) {
            $query->where('manifest_loads.carrier_organization_id', $tenantId)
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('branches')
                    ->whereColumn('branches.id', 'manifest_loads.generator_branch_id')
                    ->where('branches.organization_id', $tenantId))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('transport_schedules')
                    ->join('branches as destination', 'destination.id', '=', 'transport_schedules.destination_branch_id')
                    ->whereColumn('transport_schedules.id', 'manifest_loads.transport_schedule_id')
                    ->where('destination.organization_id', $tenantId))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('transport_schedules')
                    ->join('waste_service_requests', 'waste_service_requests.id', '=', 'transport_schedules.waste_service_request_id')
                    ->whereColumn('transport_schedules.id', 'manifest_loads.transport_schedule_id')
                    ->where('waste_service_requests.flow_type', WasteServiceRequest::FLOW_CHAIN)
                    ->where('waste_service_requests.gestor_organization_id', $tenantId));
        });
    }

    /**
     * Spec 013 (P9): el modo de la firma lo deduce el servidor por la
     * organización del actor, nunca por un campo del cliente. Encargado:
     * REMOTE solo si el actor es del Generador y no de la transportadora (en
     * el autotransporte son la misma organización: ON_SITE).
     *
     * Spec 014 (US6, T068, aclaración 32): transportador (`DRIVER`) en un
     * manifiesto de recorrido: REMOTE si lo registra un usuario de la
     * transportadora sin alcance por asignación (Logística o ADMINISTRADOR;
     * la política exige además `allowsRemoteCarrierSignature()`: reemplazo o,
     * spec 016 aclaración 5, generado antes de un tramo de reasignación); el Conductor/Auxiliar
     * siempre firma ON_SITE. En el flujo sin recorrido no cambia (ON_SITE).
     */
    public function captureModeFor(User $actor, ?string $role = null, ?ManifestLoadActorContext $context = null): string
    {
        $tenantId = $actor->tenant_organization_id;

        if ($role === ManifestLoadSignature::ROLE_DRIVER) {
            $context = ManifestLoadActorContext::for($actor, $this, $context);

            return ! $actor->isPlatformStaff()
                && $tenantId !== null
                && $tenantId === $this->carrier_organization_id
                && $this->transport_route_stop_id !== null
                && ! $context->seesOnlyAssigned()
                // Spec 014 (T073, aclaraciones 35 y 39): el usuario con
                // LOGÍSTICA/ADMINISTRADOR que es la tripulación de este
                // manifiesto firma en sitio, también en un reemplazo (el modo
                // lo fija el servidor; no hay remota para él aquí).
                && ! $context->isCrew()
                ? ManifestLoadSignature::CAPTURE_REMOTE
                : ManifestLoadSignature::CAPTURE_ON_SITE;
        }

        return ! $actor->isPlatformStaff()
            && $tenantId !== null
            && $tenantId !== $this->carrier_organization_id
            && $tenantId === $this->generatorOrganizationId()
            ? ManifestLoadSignature::CAPTURE_REMOTE
            : ManifestLoadSignature::CAPTURE_ON_SITE;
    }

    /**
     * Spec 014 (US6, T068, aclaración 32): manifiesto que se volvió a generar
     * por una corrección -- otro, anulado, apunta a este con
     * `replaced_by_manifest_load_id`.
     */
    public function isReplacement(): bool
    {
        // Revisión de código (hallazgo 8): la relación `replaces()`, sin
        // consultar de nuevo si ya viene cargada (p. ej. en el detalle).
        return $this->relationLoaded('replaces') ? $this->replaces !== null : $this->replaces()->exists();
    }

    /**
     * Spec 016 (aclaración 5, FR-012a, research R6): Logística o ADMINISTRADOR
     * del transportador pueden registrar la firma del transportador de forma
     * remota si el manifiesto es un reemplazo (aclaración 32 de la spec 014)
     * o si se generó antes de un tramo de reasignación del recorrido
     * (transbordo `TRANSFER` o cambio de tripulación `CREW_CHANGE`) con
     * `started_at` posterior a su `created_at`. El tramo `START` no cuenta:
     * es la salida del inicio, no una reasignación.
     *
     * Comparación estricta (`>`): las dos columnas van al segundo, así que un
     * manifiesto generado en el mismo segundo del tramo no se habilita
     * (falla cerrado).
     */
    public function allowsRemoteCarrierSignature(): bool
    {
        return $this->isReplacement() || $this->generatedBeforeReassignmentSegment();
    }

    /** Aclaración 5: hay un tramo TRANSFER o CREW_CHANGE posterior a la generación. */
    public function generatedBeforeReassignmentSegment(): bool
    {
        return $this->reassignmentSegmentsAfterGeneration()?->exists() ?? false;
    }

    /**
     * Spec 016 (aclaración 18, T020): el tramo que habilita la firma remota
     * del transportador -- el primer TRANSFER o CREW_CHANGE posterior a la
     * generación --, o null. Se registra en la auditoría de la firma.
     */
    public function reassignmentSegmentEnablingRemoteSignature(): ?TransportRouteSegment
    {
        return $this->reassignmentSegmentsAfterGeneration()?->orderBy('started_at')->orderBy('sequence')->first();
    }

    /** @return Builder<TransportRouteSegment>|null */
    private function reassignmentSegmentsAfterGeneration(): ?Builder
    {
        if ($this->transport_route_stop_id === null || $this->created_at === null) {
            return null;
        }

        return TransportRouteSegment::query()
            ->whereIn('transport_route_id', TransportRouteStop::query()->whereKey($this->transport_route_stop_id)->select('transport_route_id'))
            ->whereIn('kind', [TransportRouteSegment::KIND_TRANSFER, TransportRouteSegment::KIND_CREW_CHANGE])
            ->where('started_at', '>', $this->created_at);
    }

    /**
     * Spec 014 (T067): recorrido de la parada del manifiesto, o null (flujo
     * sin recorrido). Hallazgo 8: antes `route()`.
     */
    public function collectionRoute(): ?TransportRoute
    {
        return $this->transport_route_stop_id === null ? null : $this->transportRouteStop()->first()?->transportRoute()->first();
    }

    /**
     * Spec 022 (T022 H1, Clarification 19): organizaciones que participan en
     * el manifiesto y pueden recibir en la bandeja el aviso enviado por
     * dirección de correo. Mismas partes que `scopeAccessibleBy()`:
     * transportador, Generador de la sede de cargue, dueño de la sede de
     * destino y, en la cadena, el Gestor de la solicitud.
     *
     * @return list<int>
     */
    public function participatingOrganizationIds(): array
    {
        $this->loadMissing(['transportSchedule.destinationBranch:id,organization_id', 'transportSchedule.wasteServiceRequest:id,flow_type,gestor_organization_id']);
        $serviceRequest = $this->transportSchedule?->wasteServiceRequest;

        return collect([
            $this->carrier_organization_id,
            $this->generatorOrganizationId(),
            $this->transportSchedule?->destinationBranch?->organization_id,
            $serviceRequest?->flow_type === WasteServiceRequest::FLOW_CHAIN ? $serviceRequest->gestor_organization_id : null,
        ])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Organización Generadora dueña de la sede de cargue -- se deriva de
     * `generator_branch_id.organization_id` (columna directa, sin necesidad
     * de atravesar `transport_schedule.waste_service_request`).
     */
    public function generatorOrganizationId(): ?int
    {
        $this->loadMissing('generatorBranch');

        return $this->generatorBranch?->organization_id;
    }
}
