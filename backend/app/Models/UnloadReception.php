<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\UnloadReceptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Spec 015 (data-model §1, research R1 y R4): recepción de un punto de
 * descargue del recorrido, una por parada UNLOAD.
 *
 * `mode` (PLATFORM | EXTERNAL) se fija al abrir; `status` avanza
 * OPEN -> DECLARED -> (WEIGHED, solo PLATFORM) -> CLOSED. Estado, modo,
 * autores y marcas de tiempo de cada paso, la marca de conciliación, el
 * manifiesto y la versión optimista solo los escribe el servicio de recepción
 * con forceFill: no van en $fillable.
 */
#[Fillable([
    'tenant_organization_id', 'transport_route_id', 'transport_route_stop_id', 'unload_request_id',
    'receiving_branch_id', 'receiving_organization_id', 'observations',
])]
class UnloadReception extends Model
{
    /** @use HasFactory<UnloadReceptionFactory> */
    use HasFactory, HasUuid;

    public const MODE_PLATFORM = 'PLATFORM';

    public const MODE_EXTERNAL = 'EXTERNAL';

    public const STATUS_OPEN = 'OPEN';

    public const STATUS_DECLARED = 'DECLARED';

    /** Solo en PLATFORM: OPERACIONES registró los pesos y se generó el MDE. */
    public const STATUS_WEIGHED = 'WEIGHED';

    public const STATUS_CLOSED = 'CLOSED';

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'requires_conciliation' => false,
        'version' => 1,
    ];

    /**
     * Spec 015 (contracts §2, revisión de código hallazgo 4) extraído para la
     * spec 017 (T023, SC-002): recepciones (ya declaradas) de las plantas de
     * la organización del usuario, en modo PLATFORM, con la Solicitud de
     * Descargue accesible. Lo comparten `GET unload-receptions` (lado planta)
     * y la tarjeta "Recepciones por registrar".
     *
     * @param  Builder<UnloadReception>  $query
     */
    public function scopeVisibleToPlant(Builder $query, User $actor): void
    {
        // Hallazgo #4 (T033): sin organización, nada.
        if ($actor->tenant_organization_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('receiving_organization_id', $actor->tenant_organization_id)
            ->where('mode', self::MODE_PLATFORM)
            ->where('status', '!=', self::STATUS_OPEN)
            ->whereHas('unloadRequest', fn ($query) => $query->accessibleBy($actor));
    }

    protected function casts(): array
    {
        return [
            'declared_at' => 'datetime',
            'weighed_at' => 'datetime',
            'closed_at' => 'datetime',
            'requires_conciliation' => 'boolean',
            'version' => 'integer',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class, 'transport_route_id');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'transport_route_stop_id');
    }

    public function unloadRequest(): BelongsTo
    {
        return $this->belongsTo(UnloadRequest::class);
    }

    public function receivingBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'receiving_branch_id');
    }

    public function receivingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'receiving_organization_id');
    }

    public function manifestUnload(): BelongsTo
    {
        return $this->belongsTo(ManifestUnload::class);
    }

    public function declaredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    public function weighedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'weighed_by');
    }

    public function groups(): HasMany
    {
        return $this->hasMany(UnloadReceptionGroup::class);
    }

    /**
     * Spec 020 (data-model §1 y §6, FR-004, FR-025): la distribución de pesos
     * VIGENTE del descargue (a lo sumo una); las anuladas no cuentan, así que
     * un descargue cuya única distribución está anulada queda "sin
     * distribución" para Readiness, la bandeja, el resumen y el backfill.
     */
    public function weightDistribution(): HasOne
    {
        return $this->hasOne(WeightDistribution::class)->whereNull('annulled_at');
    }

    /** Spec 015 (US3, R7): comprobantes vigentes del gestor externo (`files`, polimórfico manual). */
    public function receipts(): HasMany
    {
        return $this->hasMany(File::class, 'entity_id')
            ->where('entity_type', 'UNLOAD_RECEPTION')
            ->where('file_category', 'UNLOAD_RECEIPT')
            ->where('is_active', true);
    }

    public function isPlatform(): bool
    {
        return $this->mode === self::MODE_PLATFORM;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }
}
