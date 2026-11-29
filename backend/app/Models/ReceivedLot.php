<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 028 (data-model `received_lots`; research R1, R4 y R5; FR-002,
 * FR-020): residuo recibido por el gestor, la unidad que se trata, se
 * certifica y (spec 027) se almacena. GROUPED: el grupo completo como un
 * solo residuo (sin ítem); PER_WASTE: un ítem del grupo. Lleva su resumen de
 * cantidades (descargada, conciliada, tratada, certificada y entregada a otro
 * gestor), que solo escribe `WasteQuantityLedger`.
 */
class ReceivedLot extends Model
{
    use HasUuid;

    public const KIND_GROUPED = ReceptionGroupHandling::MODE_GROUPED;

    public const KIND_PER_WASTE = ReceptionGroupHandling::MODE_PER_WASTE;

    public const NOT_FOUND_MESSAGE = 'El residuo recibido no existe.';

    protected function casts(): array
    {
        return [
            'unloaded_kg' => 'decimal:3',
            'conciliated_kg' => 'decimal:3',
            'treated_kg' => 'decimal:3',
            'certified_kg' => 'decimal:3',
            'delivered_kg' => 'decimal:3',
        ];
    }

    public function isGrouped(): bool
    {
        return $this->kind === self::KIND_GROUPED;
    }

    public function handling(): BelongsTo
    {
        return $this->belongsTo(ReceptionGroupHandling::class, 'reception_group_handling_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroup::class, 'unload_reception_group_id');
    }

    public function groupItem(): BelongsTo
    {
        return $this->belongsTo(UnloadReceptionGroupItem::class, 'unload_reception_group_item_id');
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(WasteTreatmentExecutionInput::class);
    }

    public function closures(): HasMany
    {
        return $this->hasMany(WasteTreatmentBalanceClosure::class);
    }

    public function commitments(): HasMany
    {
        return $this->hasMany(CertificateLotCommitment::class);
    }
}
