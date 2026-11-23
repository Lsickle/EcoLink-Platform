<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Policies\ConciliationPolicy;
use Database\Factories\ConciliationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Spec 019 (data-model §1, research R1 a R6; CU-073): conciliación de pesos de
 * un grupo tratamiento + gestor fuera de tolerancia (spec 015), entre la
 * transportadora (`carrier_organization_id`) y la receptora
 * (`receiving_organization_id`).
 *
 * Lo que se copia del grupo al abrir (FR-013) y las partes van en $fillable.
 * El estado (motor de workflow, R2), el turno, el acuerdo y la versión solo
 * los escriben el servicio de conciliación y `ConciliationWorkflowService`
 * con forceFill.
 */
#[Fillable([
    'tenant_organization_id', 'reference_number', 'unload_reception_group_id', 'unload_reception_id',
    'transport_route_id', 'manifest_unload_id', 'carrier_organization_id', 'receiving_organization_id', 'mode',
    'opened_by_user_id', 'opened_by_organization_id', 'loaded_weight_kg', 'declared_unload_kg',
    'received_weight_kg', 'discrepancy_kg', 'discrepancy_percentage', 'tolerance_percent',
])]
class Conciliation extends Model
{
    /** @use HasFactory<ConciliationFactory> */
    use HasFactory, HasUuid;

    /** Research R3: las dos partes negocian por turnos. */
    public const MODE_BILATERAL = 'BILATERAL';

    /** Research R3: gestor externo (EXTERNAL) o misma organización; actúa la transportadora. */
    public const MODE_SINGLE_PARTY = 'SINGLE_PARTY';

    /** Research R4: mismo 404 para un uuid inexistente, mal formado o no visible. */
    public const NOT_FOUND_MESSAGE = 'No se encontró la conciliación.';

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'loaded_weight_kg' => 'decimal:3',
            'declared_unload_kg' => 'decimal:3',
            'received_weight_kg' => 'decimal:3',
            'discrepancy_kg' => 'decimal:3',
            'discrepancy_percentage' => 'decimal:2',
            'tolerance_percent' => 'decimal:2',
            'agreed_quantity_kg' => 'decimal:3',
            'agreed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Research R4: el actor ve la conciliación si tiene `conciliations.read` y
     * su organización es la transportadora o la receptora; el staff con el
     * permiso las ve todas. Definición única en
     * `ConciliationPolicy::applyVisibility()`/`partiesClause()`; su espejo en
     * memoria es `ConciliationPolicy::view()`.
     * El lado receptor exige la recepción `mode = PLATFORM` (H2, gestor de
     * referencia: en una EXTERNAL solo ven la transportadora y el staff).
     *
     * @param  Builder<Conciliation>  $query
     */
    public function scopeVisibleTo(Builder $query, User $actor): void
    {
        ConciliationPolicy::applyVisibility($query, $actor, fn (Builder $query, int $organizationId) => ConciliationPolicy::partiesClause(
            $query, $organizationId, 'carrier_organization_id', 'receiving_organization_id',
            fn (Builder $receiver) => $receiver->whereHas('reception', fn (Builder $reception) => $reception->where('mode', UnloadReception::MODE_PLATFORM)),
        ));
    }

    /**
     * Research R4: resuelve por uuid y responde el mismo 404 si no existe,
     * está mal formado o el actor no la ve (`ConciliationPolicy::view()`).
     */
    public static function findVisibleOrFail(string $uuid, User $actor): self
    {
        $conciliation = Str::isUuid($uuid) ? self::query()->where('uuid', $uuid)->first() : null;

        if ($conciliation === null || ! Gate::forUser($actor)->allows('view', $conciliation)) {
            abort(404, self::NOT_FOUND_MESSAGE);
        }

        return $conciliation;
    }

    public function isAgreed(): bool
    {
        return $this->agreed_at !== null;
    }

    public function isSingleParty(): bool
    {
        return $this->mode === self::MODE_SINGLE_PARTY;
    }

    /** Código del catálogo del motor (`OPEN` | `AGREED`), R2. */
    public function statusCode(): ?string
    {
        return $this->conciliationStatus?->code;
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroup::class, 'unload_reception_group_id');
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(UnloadReception::class, 'unload_reception_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'transport_route_id');
    }

    public function manifestUnload(): BelongsTo
    {
        return $this->belongsTo(ManifestUnload::class);
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function carrierOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'carrier_organization_id');
    }

    public function receivingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'receiving_organization_id');
    }

    public function awaitingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'awaiting_organization_id');
    }

    public function openedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function openedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'opened_by_organization_id');
    }

    public function agreedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agreed_by_user_id');
    }

    public function agreedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'agreed_by_organization_id');
    }

    public function conciliationStatus(): BelongsTo
    {
        return $this->belongsTo(ConciliationStatus::class);
    }

    /** FR-018: propuestas en orden. */
    public function proposals(): HasMany
    {
        return $this->hasMany(ConciliationProposal::class)->orderBy('sequence');
    }

    /** Spec 019 (contracts §1): la última propuesta, para las filas de la bandeja. */
    public function latestProposal(): HasOne
    {
        return $this->hasOne(ConciliationProposal::class)->latestOfMany('sequence');
    }

    /** FR-007: a lo sumo una pendiente (UNIQUE parcial). */
    public function pendingProposal(): HasOne
    {
        return $this->hasOne(ConciliationProposal::class)->where('status', ConciliationProposal::STATUS_PENDING);
    }
}
