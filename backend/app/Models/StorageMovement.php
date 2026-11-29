<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\StorageMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 027 (data-model `storage_movements`; research R1; FR-009 a FR-014,
 * FR-019, FR-023): libro de solo inserción de los movimientos del inventario,
 * con los saldos antes y después de los espacios afectados (`balances`).
 *
 * RETURN lleva en `from_location_id` el espacio del que había salido hacia el
 * tratamiento y en `to_location_id` ese mismo espacio, o NULL si volvió a Por
 * ubicar (FR-012a).
 */
class StorageMovement extends Model
{
    /** @use HasFactory<StorageMovementFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    public const PLACE = 'PLACE';

    public const TRANSFER = 'TRANSFER';

    public const TREATMENT = 'TREATMENT';

    public const RETURN = 'RETURN';

    public const DELIVERY = 'DELIVERY';

    public const SHRINKAGE = 'SHRINKAGE';

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3',
            'quantity_l_out' => 'decimal:3',
            'quantity_l_in' => 'decimal:3',
            'balances' => 'array',
        ];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ReceivedLot::class, 'received_lot_id');
    }

    public function from(): BelongsTo
    {
        // Revisión B5: el historial lee también los espacios borrados.
        return $this->belongsTo(BranchLocation::class, 'from_location_id')->withTrashed();
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(BranchLocation::class, 'to_location_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentExecution::class, 'waste_treatment_execution_id');
    }
}
