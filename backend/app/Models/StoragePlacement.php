<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\StoragePlacementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 027 (data-model `storage_placements`; research R1; FR-008): saldo
 * vigente de un residuo recibido (spec 028) en un espacio de almacenamiento
 * (spec 026). Uno por residuo y espacio; en 0 queda como historia. Litros solo
 * en espacios en litros. Lo escribe `StorageInventoryService` con forceFill.
 */
class StoragePlacement extends Model
{
    /** @use HasFactory<StoragePlacementFactory> */
    use HasFactory, HasUuid;

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3',
            'quantity_l' => 'decimal:3',
            'first_placed_at' => 'datetime',
            'last_moved_at' => 'datetime',
        ];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ReceivedLot::class, 'received_lot_id');
    }

    public function space(): BelongsTo
    {
        // Revisión B5: la estancia de un espacio borrado conserva su historial.
        return $this->belongsTo(BranchLocation::class, 'branch_location_id')->withTrashed();
    }

    public function firstPlacedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_placed_by');
    }
}
