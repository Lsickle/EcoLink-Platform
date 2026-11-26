<?php

namespace App\Models;

use Database\Factories\CertificateItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spec 021 (data-model §2, research R2 y R5): un residuo del certificado,
 * con la cantidad certificada (suma de las líneas de distribución
 * confirmadas, FR-002; > 0, Clarification 25), el tratamiento, el método de
 * disposición (precargado, editable en borrador, FR-005) y las fechas de
 * tratamiento (obligatorias para emitir, FR-006). Con el certificado
 * emitido, la fila no cambia (trigger `certificate_items_frozen`).
 */
#[Fillable([
    'certificate_id', 'waste_id', 'quantity_kg', 'treatment_id', 'treatment_name_snapshot', 'disposal_method',
    'first_received_on', 'treated_from', 'treated_until',
])]
class CertificateItem extends Model
{
    /** @use HasFactory<CertificateItemFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'quantity_kg' => 'decimal:3',
            'first_received_on' => 'date',
            'treated_from' => 'date',
            'treated_until' => 'date',
        ];
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class);
    }

    /**
     * Incluye residuos borrados (soft delete): el certificado conserva el
     * nombre, la corriente y la peligrosidad en el PDF firmado y el detalle.
     */
    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class)->withTrashed();
    }

    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(CertificateItemSource::class);
    }
}
