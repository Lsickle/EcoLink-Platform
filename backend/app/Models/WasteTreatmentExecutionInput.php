<?php

namespace App\Models;

use Database\Factories\WasteTreatmentExecutionInputFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 025 (data-model §3; FR-004, FR-005): un residuo dentro de un
 * tratamiento, con la cantidad tratada en kg. Desde la spec 028 (research R3,
 * FR-004) el residuo es un lote recibido (`received_lots`, agrupado o por
 * residuo), no una línea de distribución.
 */
#[Fillable(['waste_treatment_execution_id', 'received_lot_id', 'quantity_kg'])]
class WasteTreatmentExecutionInput extends Model
{
    /** @use HasFactory<WasteTreatmentExecutionInputFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['quantity_kg' => 'decimal:3'];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentExecution::class, 'waste_treatment_execution_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ReceivedLot::class, 'received_lot_id');
    }
}
