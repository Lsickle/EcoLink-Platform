<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 012b (FR-005, US6, research R3/R6.5, data-model): lote de sugerencias
 * de ubicación. Tabla `branch_location_batches` (el prefijo `BranchGeolocation`
 * evita chocar con `BranchLocation`, que es Muelles). El lote NUNCA confirma.
 */
#[Fillable(['organization_id', 'include_not_found', 'total', 'requested_by'])]
class BranchGeolocationBatch extends Model
{
    protected $table = 'branch_location_batches';

    public const QUEUED = 'QUEUED';

    public const RUNNING = 'RUNNING';

    public const PAUSED = 'PAUSED_RATE_LIMITED';

    public const DONE = 'DONE';

    public const FAILED = 'FAILED';

    public const CANCELLED = 'CANCELLED';

    public const ACTIVE_STATUSES = [self::QUEUED, self::RUNNING, self::PAUSED];

    /** Segundos por sede (throttle de 1,1 s, contracts). */
    public const SECONDS_PER_BRANCH = 1.1;

    protected $attributes = ['status' => self::QUEUED];

    protected function casts(): array
    {
        return [
            'include_not_found' => 'boolean',
            'total' => 'integer',
            'processed' => 'integer',
            'found' => 'integer',
            'not_found' => 'integer',
            'failed' => 'integer',
            'cache_hits' => 'integer',
            'last_branch_id' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /**
     * Sedes que el lote procesa: activas, sin ubicación, con dirección y
     * municipio, y sin "sin resultado" previo salvo `include_not_found`.
     */
    public static function targetBranches(?int $organizationId, bool $includeNotFound)
    {
        return Branch::query()
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->where('is_active', true)
            ->where('location_status', Branch::LOCATION_NONE)
            ->whereNotNull('municipality_id')
            ->whereNotNull('address')
            ->where('address', '<>', '')
            ->when(! $includeNotFound, fn ($query) => $query->where(fn ($query) => $query
                ->whereNull('location_suggestion_status')
                ->orWhere('location_suggestion_status', '<>', Branch::SUGGESTION_NOT_FOUND)));
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'organization_id' => $this->organization_id,
            'include_not_found' => (bool) $this->include_not_found,
            'total' => $this->total,
            'processed' => $this->processed,
            'found' => $this->found,
            'not_found' => $this->not_found,
            'failed' => $this->failed,
            'cache_hits' => $this->cache_hits,
            'estimated_seconds_left' => round(max(0, $this->total - $this->processed) * self::SECONDS_PER_BRANCH, 1),
            'message' => $this->message,
            'started_at' => $this->started_at?->toJSON(),
            'finished_at' => $this->finished_at?->toJSON(),
        ];
    }
}
