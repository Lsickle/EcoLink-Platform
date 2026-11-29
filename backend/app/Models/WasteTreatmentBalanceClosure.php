<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteTreatmentBalanceClosureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Spec 025 (data-model §6, FR-010, Clarification 6): cierre del saldo de un
 * residuo con justificación (p. ej. merma por humedad). Solo inserción
 * (trigger); no se revierte. Desde la spec 028 (research R3, Clarification
 * 16) es de un lote recibido y un lote admite varios cierres.
 */
#[Fillable(['received_lot_id', 'organization_id', 'quantity_kg', 'justification', 'closed_by'])]
class WasteTreatmentBalanceClosure extends Model
{
    /** @use HasFactory<WasteTreatmentBalanceClosureFactory> */
    use HasFactory, HasUuid;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['quantity_kg' => 'decimal:3'];
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ReceivedLot::class, 'received_lot_id');
    }

    /** Spec 028 (Clarification 22): evidencias del cierre (`waste_treatment_balance_closure_files`). */
    public function evidences(): BelongsToMany
    {
        return $this->belongsToMany(File::class, 'waste_treatment_balance_closure_files', 'waste_treatment_balance_closure_id', 'file_id')
            ->withPivot(['uploaded_by', 'created_at']);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
