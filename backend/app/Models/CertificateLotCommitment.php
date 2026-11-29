<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 028 (data-model `certificate_lot_commitments`; research R4; FR-009,
 * FR-011): kilos de un tratamiento finalizado o de un cierre de saldo de un
 * lote asignados a un certificado al emitirlo, en orden cronológico. Se
 * liberan (`released_at`) al revocar el certificado. Solo inserción y una
 * liberación (trigger).
 */
class CertificateLotCommitment extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3',
            'released_at' => 'datetime',
        ];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ReceivedLot::class, 'received_lot_id');
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentExecution::class, 'waste_treatment_execution_id');
    }

    public function closure(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentBalanceClosure::class, 'waste_treatment_balance_closure_id');
    }
}
