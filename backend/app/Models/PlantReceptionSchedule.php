<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\PlantReceptionScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (plant_reception_schedules, D-PRG-02) -- Fase 4 "Cita de
// Recepción en Planta". Desde la spec 010 la programa solo la planta
// receptora (DRAFT -> SCHEDULED -> CANCELLED, `PlantReceptionScheduleService`);
// el flujo bilateral (propuesta/contrapropuesta/confirmación) se retiró. Ver docblock de la migración
// create_plant_reception_schedules_table para el detalle completo (status
// VARCHAR libre a propósito, NO motor de Workflow genérico -- gestionado
// por `PlantReceptionScheduleService`).
//
// `status`/`has_unnotified_changes`/`last_notified_*`/`cancelled_*`/
// `confirmed_by`/`confirmed_at`/`counter_proposed_*`/
// `version_number`/`parent_schedule_id` se retiran deliberadamente del
// $fillable -- SOLO deben cambiar vía `PlantReceptionScheduleService`
// (forceFill()), nunca vía mass-assignment directo de un input externo.
#[Fillable([
    'tenant_organization_id', 'unload_request_id', 'receiving_branch_id',
    'dock_location_id', 'scheduled_date', 'scheduled_start_at',
    'scheduled_end_at', 'proposed_by_role', 'proposed_by_user_id',
    'proposed_at', 'reschedule_reason', 'rejection_reason', 'is_active',
    'metadata', 'created_by', 'updated_by',
])]
class PlantReceptionSchedule extends Model
{
    /** @use HasFactory<PlantReceptionScheduleFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /**
     * Spec 010 (code-review 2): se guardan los microsegundos. El cliente manda
     * `expected_updated_at` (el `updated_at` que vio) y el servidor lo compara
     * dentro del bloqueo; con segundos, dos cambios en el mismo segundo no se
     * distinguirían.
     */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * Spec 010 (FR-001, decisión 7): la cita nace en Borrador y solo la ve la
     * planta receptora.
     */
    public const STATUS_DRAFT = 'DRAFT';

    /** Spec 010 (decisión 7): notificada al Generador al menos una vez. */
    public const STATUS_SCHEDULED = 'SCHEDULED';

    /**
     * Spec 010 (decisión 13, FR-018): cancelada y notificada en un paso;
     * `is_active=false`, la solicitud vuelve a quedar sin cita vigente.
     */
    public const STATUS_CANCELLED = 'CANCELLED';

    /**
     * Solo en filas históricas de reprogramaciones del flujo bilateral. Los
     * demás estados viejos (PROPOSED, COUNTER_PROPOSED, CONFIRMED) los
     * convirtió la migración `2026_11_08_000006` (decisión 12) y ya no existen.
     */
    public const STATUS_SUPERSEDED = 'SUPERSEDED';

    /** Estados de una cita vigente (`is_active=true`). */
    public const VIGENTE_STATUSES = [self::STATUS_DRAFT, self::STATUS_SCHEDULED];

    /**
     * Valores de `proposed_by_role`. Desde la spec 010 solo se escribe
     * RECEPTION_COORDINATOR (programa la planta, decisión 1); los demás
     * quedan en filas históricas y en la migración `2026_11_08_000003`.
     */
    public const ROLE_LOGISTICS_COORDINATOR = 'LOGISTICS_COORDINATOR';

    public const ROLE_GENERATOR = 'GENERATOR';

    public const ROLE_RECEPTION_COORDINATOR = 'RECEPTION_COORDINATOR';

    public const ROLE_INTERMEDIARY = 'INTERMEDIARY';

    /**
     * Panel de la cita (2026-11-07) y spec 010: campos de usuario que no se
     * exponen a quien no es personal de plataforma. `counter_*` y
     * `confirmed_*` (historial del flujo bilateral) tampoco se exponen.
     */
    public const USER_FIELDS = [
        'proposed_by_user_id', 'counter_proposed_by', 'confirmed_by', 'created_by', 'updated_by',
        'last_notified_by', 'cancelled_by',
        'proposedByUser', 'counterProposedByUser', 'confirmedByUser', 'lastNotifiedByUser',
    ];

    /**
     * Spec 010 (contracts/api.md): columnas del flujo bilateral que dejan de
     * exponerse a todos, también al personal de EcoLink.
     */
    public const LEGACY_FIELDS = [
        'proposed_by_role', 'proposed_by_user_id', 'proposed_at',
        'counter_proposed_date', 'counter_proposed_start_at', 'counter_proposed_end_at',
        'counter_proposed_by', 'counter_proposed_by_role', 'counter_proposed_at',
        'confirmed_by', 'confirmed_at', 'reschedule_reason', 'rejection_reason',
        'version_number', 'parent_schedule_id',
    ];

    /**
     * Spec 015 (T038a, aclaración 17) extraído para la spec 017 (T024): el
     * calendario muestra las citas de solicitudes Aprobadas o ya Recibidas.
     *
     * @param  Builder<PlantReceptionSchedule>  $query
     */
    public function scopeOfAgendaRequests(Builder $query): void
    {
        $query->whereHas('unloadRequest', fn (Builder $query) => $query->whereHas('unloadRequestStatus', fn (Builder $query) => $query->whereIn('code', ['APPROVED', 'RECEIVED'])));
    }

    /**
     * Spec 017 (T024): movido desde `PlantReceptionScheduleController` sin
     * cambios, para reutilizarlo en la tarjeta "Citas de recepción de hoy".
     *
     * Fila por fila: la planta ve todo lo de su sede; el lado que pide solo
     * sus solicitudes y nunca un Borrador (FR-003).
     *
     * Hallazgo ALTO (especialista-seguridad, 2026-07-20): un actor con
     * `tenant_organization_id=NULL` produciría `carrier_organization_id IS
     * NULL` (columna NULLABLE, D-PRG-02) -- fuga cross-tenant. Lista vacía.
     */
    public function scopeVisibleTo(Builder $query, User $actor): void
    {
        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $query) use ($tenantId) {
            $query->whereHas('receivingBranch', fn (Builder $query) => $query->where('organization_id', $tenantId))
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', '!=', self::STATUS_DRAFT)
                    ->whereHas('unloadRequest', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                        ->where('carrier_organization_id', $tenantId)
                        // Spec 010 (decisión 10): el Subgestor de la cadena ve la cita.
                        ->orWhere('target_organization_id', $tenantId)
                        // Spec 010 (decisión 16, T033f): el Generador dueño de la
                        // sede de origen (recolección), en solo lectura.
                        // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en una UR de recorrido.
                        ->orWhere(fn (Builder $query) => $query
                            ->whereNull('transport_route_id')
                            ->whereHas('originBranch', fn (Builder $query) => $query->where('organization_id', $tenantId))))));
        });
    }

    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'scheduled_start_at' => 'datetime',
            'scheduled_end_at' => 'datetime',
            'proposed_at' => 'datetime',
            'counter_proposed_date' => 'date',
            'counter_proposed_start_at' => 'datetime',
            'counter_proposed_end_at' => 'datetime',
            'counter_proposed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'has_unnotified_changes' => 'boolean',
            'last_notified_at' => 'datetime',
            'last_notified_start_at' => 'datetime',
            'last_notified_end_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'version_number' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function unloadRequest(): BelongsTo
    {
        return $this->belongsTo(UnloadRequest::class);
    }

    public function receivingBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'receiving_branch_id');
    }

    /** Spec 026 (R1): solo muelles; un espacio de almacenamiento nunca es el muelle de una cita. */
    public function dockLocation(): BelongsTo
    {
        return $this->belongsTo(BranchLocation::class, 'dock_location_id')->where('location_type', BranchLocation::TYPE_DOCK);
    }

    public function proposedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by_user_id');
    }

    public function counterProposedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counter_proposed_by');
    }

    public function confirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function lastNotifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_notified_by');
    }

    /** Spec 010 (R3): envíos de "Notificar agendamiento", el último primero. */
    public function notifications(): HasMany
    {
        return $this->hasMany(PlantReceptionScheduleNotification::class)->orderByDesc('notified_at')->orderByDesc('id');
    }

    /**
     * Spec 010: la cita está vigente (Borrador o Programada) -- la solicitud
     * no vuelve al panel de pendientes mientras lo esté.
     */
    public function isVigente(): bool
    {
        return $this->is_active && $this->deleted_at === null && in_array($this->status, self::VIGENTE_STATUSES, true);
    }

    public function parentSchedule(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_schedule_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Eje de aislamiento: mismo criterio DUAL que
     * `UnloadRequest::isAccessibleBy()` -- se delega en la solicitud dueña.
     */
    public function isAccessibleBy(User $actor): bool
    {
        $this->loadMissing('unloadRequest');

        return $this->unloadRequest !== null && $this->unloadRequest->isAccessibleBy($actor);
    }
}
