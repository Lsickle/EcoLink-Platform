<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteServiceRequestItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (Módulo Solicitudes de Servicio, detalle):
// waste_service_request_items -- detalle de residuos de una
// `waste_service_request`. `waste_treatment_approval_id` (D-S01) fija, POR
// ÍTEM, cuál evaluación/Gestor aplica -- ver docblock de la migración
// create_waste_service_request_items_table para el detalle completo de las
// decisiones aplicadas (D-S01/D-S06/D-S10/D-S11).
#[Fillable([
    'tenant_organization_id', 'service_request_id', 'item_sequence', 'waste_id',
    'waste_treatment_approval_id', 'waste_name_snapshot', 'waste_code_snapshot',
    'treatment_snapshot', 'estimated_quantity', 'actual_quantity', 'estimated_weight',
    'actual_weight', 'measurement_unit_id', 'packaging_type', 'physical_state_id',
    'is_stackable', 'requires_forklift', 'requires_isolation', 'height', 'width',
    'length', 'calculated_volume', 'item_status_id', 'observations', 'is_active', 'metadata',
])]
class WasteServiceRequestItem extends Model
{
    /** @use HasFactory<WasteServiceRequestItemFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /**
     * Spec 028 (contracts §5, FR-025): el resumen de cantidades no sale en
     * `toArray()`; el detalle lo presenta como `quantities` con las etapas que
     * cada parte puede ver.
     */
    protected $hidden = ['initial_kg', 'loaded_kg', 'unloaded_kg', 'conciliated_kg', 'distributed_kg', 'treated_kg', 'certified_kg'];

    protected function casts(): array
    {
        return [
            'item_sequence' => 'integer',
            'estimated_quantity' => 'decimal:2',
            'actual_quantity' => 'decimal:2',
            'estimated_weight' => 'decimal:2',
            'actual_weight' => 'decimal:2',
            'is_stackable' => 'boolean',
            'requires_forklift' => 'boolean',
            'requires_isolation' => 'boolean',
            'height' => 'decimal:2',
            'width' => 'decimal:2',
            'length' => 'decimal:2',
            'calculated_volume' => 'decimal:3',
            'is_active' => 'boolean',
            'metadata' => 'array',
            // Spec 014 (data-model §3): las escribe el servicio del residuo
            // adicional con forceFill; no van en $fillable.
            'added_on_site_at' => 'datetime',
            'on_site_plant_warning' => 'boolean',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(WasteServiceRequest::class, 'service_request_id');
    }

    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    /**
     * D-S01: fija el Gestor/tratamiento aplicable a ESTE ítem -- puede
     * diferir entre ítems de la misma solicitud (D-S01) y el tratamiento
     * finalmente aplicado podría diferir del solicitado (D-S06, resolución
     * diferida a un futuro módulo de Tratamientos/Certificados).
     */
    public function wasteTreatmentApproval(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentApproval::class);
    }

    public function measurementUnit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class);
    }

    public function physicalState(): BelongsTo
    {
        return $this->belongsTo(PhysicalState::class);
    }

    /**
     * D-S10: catálogo SEPARADO de la cabecera -- viabilidad de recolección
     * de este ítem específico.
     */
    public function itemStatus(): BelongsTo
    {
        return $this->belongsTo(ServiceItemStatus::class, 'item_status_id');
    }

    /**
     * Spec 012 (FR-006, FR-033, research R2/R6): la fila ACTIVA de
     * programación del residuo (recorrido o pantalla vieja), la misma
     * condición del índice único parcial `transport_schedule_items_active_unique`.
     * Sin ella, el residuo está pendiente de programar.
     */
    public function activeTransportScheduleItem(): HasOne
    {
        return $this->hasOne(TransportScheduleItem::class)->where('is_active', true);
    }

    /** Spec 014 (FR-030): quién incluyó el residuo en el punto. */
    public function addedOnSiteBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_on_site_by');
    }

    /** Spec 014 (FR-030): parada donde se agregó. */
    public function addedOnSiteStop(): BelongsTo
    {
        return $this->belongsTo(TransportRouteStop::class, 'added_on_site_stop_id');
    }

    /** Spec 014 (FR-035): quién lo retiró antes de Recogido. */
    public function withdrawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    /** Spec 014 (FR-030): "Incluido en sitio a solicitud del Generador". */
    public function isAddedOnSite(): bool
    {
        return $this->added_on_site_at !== null;
    }
}
