<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\BranchLocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (branch_locations) -- Fase 4 "Cita de Recepción en Planta",
// CRUD mínimo acotado a "muelles" (ver docblock de la migración
// create_branch_locations_table).
//
// Spec 026 (research R1, D-TRT 2026-07-10): la tabla también guarda los
// espacios de almacenamiento (`location_type = STORAGE`, con área, alto,
// capacidad, unidad, umbrales y huella). Las pantallas y listados de muelles
// usan `docks()`. Las columnas de espacio no van en `$fillable`: solo las
// escribe `StorageLayoutService` (forceFill).
#[Fillable([
    'tenant_organization_id', 'branch_id', 'code', 'name', 'is_active',
    'created_by', 'updated_by',
])]
class BranchLocation extends Model
{
    /** @use HasFactory<BranchLocationFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const TYPE_DOCK = 'DOCK';

    public const TYPE_STORAGE = 'STORAGE';

    public const UNIT_KG = 'KG';

    public const UNIT_LITERS = 'L';

    public const UNITS = [self::UNIT_KG, self::UNIT_LITERS];

    /** @var array<string, mixed> */
    protected $attributes = [
        'location_type' => self::TYPE_DOCK,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'height_m' => 'integer',
            'max_capacity' => 'decimal:3',
            'warn_pct' => 'integer',
            'crit_pct' => 'integer',
            'coordinate_x' => 'integer',
            'coordinate_y' => 'integer',
            'canvas_width' => 'integer',
            'canvas_height' => 'integer',
        ];
    }

    /** Muelles de las citas de recepción (todo lo que existía antes de la spec 026). */
    public function scopeDocks(Builder $query): Builder
    {
        return $query->where('location_type', self::TYPE_DOCK);
    }

    /** Spec 026: espacios de almacenamiento. */
    public function scopeStorageSpaces(Builder $query): Builder
    {
        return $query->where('location_type', self::TYPE_STORAGE);
    }

    public function isDock(): bool
    {
        return $this->location_type === self::TYPE_DOCK;
    }

    public function storageArea(): BelongsTo
    {
        return $this->belongsTo(StorageArea::class);
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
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
     * Eje de aislamiento: se deriva de la organización dueña de la sede
     * (`branch_id.organization_id`), mismo criterio que `Vehicle`/`Branch`.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organizationId() === $actor->tenant_organization_id;
    }

    public function organizationId(): ?int
    {
        $this->loadMissing('branch');

        return $this->branch?->organization_id;
    }
}
