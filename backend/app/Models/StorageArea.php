<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\StorageAreaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 026 (data-model §2, FR-002, FR-003): área de un piso, en metros
 * enteros. RECT: esquina (`x`, `y`), `length` (eje X), `width` (eje Y) y
 * `layout` (árbol de cortes); ELLIPSE: centro (`x`, `y`) y radios; POLYGON:
 * origen (`x`, `y`) y `points` relativos. Sus espacios son filas STORAGE de
 * `branch_locations`. La geometría la valida `StorageGeometry`.
 */
#[Fillable([
    'storage_floor_id', 'name', 'shape', 'x', 'y', 'width', 'length', 'radius_x', 'radius_y',
    'points', 'layout', 'created_by', 'updated_by',
])]
class StorageArea extends Model
{
    /** @use HasFactory<StorageAreaFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    public const SHAPE_RECT = 'RECT';

    public const SHAPE_POLYGON = 'POLYGON';

    public const SHAPE_ELLIPSE = 'ELLIPSE';

    public const SHAPES = [self::SHAPE_RECT, self::SHAPE_POLYGON, self::SHAPE_ELLIPSE];

    protected function casts(): array
    {
        return [
            'x' => 'integer',
            'y' => 'integer',
            'width' => 'integer',
            'length' => 'integer',
            'radius_x' => 'integer',
            'radius_y' => 'integer',
            'points' => 'array',
            'layout' => 'array',
            'version' => 'integer',
        ];
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(StorageFloor::class, 'storage_floor_id');
    }

    public function spaces(): HasMany
    {
        return $this->hasMany(BranchLocation::class)->where('location_type', BranchLocation::TYPE_STORAGE);
    }
}
