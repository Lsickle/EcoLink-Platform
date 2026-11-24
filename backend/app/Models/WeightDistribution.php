<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Policies\WeightDistributionPolicy;
use Database\Factories\WeightDistributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Spec 020 (data-model §1, research R2, R3, R6, R8 y R10; CU-073.8):
 * distribución de los pesos de un descargue cerrado entre los generadores,
 * una VIGENTE por recepción (FR-004); las anuladas se conservan aparte
 * (FR-025, data-model §6, scope `current()`).
 *
 * Solo las partes van en $fillable. El estado (motor de workflow, R2), el
 * modo (R3), la huella (R6), la versión, el borrador guardado y la
 * confirmación los escriben `WeightDistributionReadiness`,
 * `WeightDistributionService` y `WeightDistributionWorkflowService` con
 * forceFill.
 */
#[Fillable([
    'tenant_organization_id', 'unload_reception_id', 'carrier_organization_id', 'receiving_organization_id',
    'created_by_trigger_user_id',
])]
class WeightDistribution extends Model
{
    /** @use HasFactory<WeightDistributionFactory> */
    use HasFactory, HasUuid;

    /** Research R3: la reparte el Subgestor (transportadora con el rol SUBGESTOR activo). */
    public const MODE_SUBGESTOR = 'SUBGESTOR';

    /** Research R3: la reparte y confirma el sistema, en proporción al peso cargado. */
    public const MODE_AUTOMATIC = 'AUTOMATIC';

    /** Research R10: pestañas de la bandeja. */
    public const TAB_PENDING = 'pending';

    public const TAB_DRAFT = 'draft';

    public const TAB_CONFIRMED = 'confirmed';

    /** Research R8: mismo 404 para un uuid inexistente, mal formado o no visible. */
    public const NOT_FOUND_MESSAGE = 'No se encontró la distribución de pesos.';

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'draft_saved_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'annulled_at' => 'datetime',
        ];
    }

    /**
     * Research R8: el actor ve la distribución si tiene
     * `weight_distributions.read` y su organización es la transportadora, o
     * la receptora de una recepción PLATFORM (`ConciliationPolicy::
     * partiesClause`); el staff con el permiso las ve todas. Definición única
     * en `WeightDistributionPolicy::applyVisibility()`; su espejo en memoria
     * es `WeightDistributionPolicy::view()`.
     *
     * @param  Builder<WeightDistribution>  $query
     */
    public function scopeVisibleTo(Builder $query, User $actor): void
    {
        WeightDistributionPolicy::applyVisibility($query, $actor, 'carrier_organization_id', 'receiving_organization_id', 'reception');
    }

    /**
     * Research R8: resuelve por uuid y responde el mismo 404 si no existe,
     * está mal formado o el actor no la ve (`WeightDistributionPolicy::view()`).
     */
    public static function findVisibleOrFail(string $uuid, User $actor): self
    {
        $distribution = Str::isUuid($uuid) ? self::query()->where('uuid', $uuid)->first() : null;

        if ($distribution === null || ! Gate::forUser($actor)->allows('view', $distribution)) {
            abort(404, self::NOT_FOUND_MESSAGE);
        }

        return $distribution;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** Spec 020 (FR-025): anulada; sigue con `confirmed_at` (conserva sus valores). */
    public function isAnnulled(): bool
    {
        return $this->annulled_at !== null;
    }

    /**
     * Spec 020 (FR-004, data-model §6): la vigente del descargue es la no
     * anulada (UNIQUE parcial `weight_distributions_current_reception_unique`).
     *
     * @param  Builder<WeightDistribution>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('annulled_at');
    }

    public function isAutomatic(): bool
    {
        return $this->mode === self::MODE_AUTOMATIC;
    }

    /** Código del catálogo del motor (`DRAFT` | `CONFIRMED` | `ANNULLED`), R2. */
    public function statusCode(): ?string
    {
        return $this->status?->code;
    }

    public function annulledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annulled_by_user_id');
    }

    /** Spec 020 (FR-025): la distribución que se preparó después de anular esta. */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_distribution_id');
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(UnloadReception::class, 'unload_reception_id');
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

    public function status(): BelongsTo
    {
        return $this->belongsTo(WeightDistributionStatus::class, 'weight_distribution_status_id');
    }

    public function draftSavedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'draft_saved_by');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function createdByTrigger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_trigger_user_id');
    }

    public function groups(): HasMany
    {
        return $this->hasMany(WeightDistributionGroup::class)->orderBy('id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WeightDistributionLine::class)->orderBy('id');
    }

    public function imports(): HasMany
    {
        return $this->hasMany(WeightDistributionImport::class)->orderBy('id');
    }
}
