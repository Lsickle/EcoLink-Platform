<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\StorageFloorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Spec 026 (data-model §1, FR-001): piso de almacenamiento de una sede.
 * `version` es la concurrencia optimista del piso (FR-010); solo la sube
 * `StorageLayoutService`.
 */
#[Fillable(['branch_id', 'name', 'sort_order', 'created_by', 'updated_by'])]
class StorageFloor extends Model
{
    /** @use HasFactory<StorageFloorFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function areas(): HasMany
    {
        return $this->hasMany(StorageArea::class);
    }
}
