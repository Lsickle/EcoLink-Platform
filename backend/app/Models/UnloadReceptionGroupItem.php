<?php

namespace App\Models;

use Database\Factories\UnloadReceptionGroupItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 015 (data-model §3, FR-017, research R3): residuo programado que compone
 * un grupo, con su peso a bordo en el punto (NULL = sin peso).
 *
 * `unloaded_weight_kg` es un estimado proporcional solo para el remanente de un
 * parcial (no es "la macro", decisión 5); lo escribe el servicio con forceFill.
 */
#[Fillable(['unload_reception_group_id', 'transport_schedule_item_id', 'loaded_weight_kg'])]
class UnloadReceptionGroupItem extends Model
{
    /** @use HasFactory<UnloadReceptionGroupItemFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'loaded_weight_kg' => 'decimal:3',
            'unloaded_weight_kg' => 'decimal:3',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroup::class, 'unload_reception_group_id');
    }

    public function scheduleItem(): BelongsTo
    {
        return $this->belongsTo(TransportScheduleItem::class, 'transport_schedule_item_id');
    }
}
