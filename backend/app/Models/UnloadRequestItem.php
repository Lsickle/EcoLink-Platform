<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\UnloadRequestItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd (unload_request_items, D-PRG-02) -- Fase 4. Detalle de
// residuos de una `unload_request`.
#[Fillable([
    'tenant_organization_id', 'unload_request_id', 'manifest_load_item_id',
    'waste_id', 'requested_quantity', 'unit_of_measure', 'packaging_type',
    'line_number', 'is_active', 'metadata', 'created_by', 'updated_by',
])]
class UnloadRequestItem extends Model
{
    /** @use HasFactory<UnloadRequestItemFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'requested_quantity' => 'decimal:3',
            'line_number' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenantOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tenant_organization_id');
    }

    public function unloadRequest(): BelongsTo
    {
        return $this->belongsTo(UnloadRequest::class);
    }

    public function manifestLoadItem(): BelongsTo
    {
        return $this->belongsTo(ManifestLoadItem::class);
    }

    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    /**
     * Spec 012 (R5, R16): residuo programado del recorrido que origina la
     * línea. `transport_schedule_item_id`, `origin_branch_id` y
     * `generator_organization_id` los fija el servidor al crear la línea
     * (forceFill, inmutables) y deciden qué Generador la ve (D4).
     */
    public function transportScheduleItem(): BelongsTo
    {
        return $this->belongsTo(TransportScheduleItem::class);
    }

    /**
     * Spec 014 (US5, FR-032, contracts §3): ids de las líneas cuyo residuo se
     * agregó en el punto ("Incluido en sitio a solicitud del Generador"), en
     * una sola consulta.
     *
     * @param  iterable<UnloadRequestItem>  $lines
     * @return list<int>
     */
    public static function addedOnSiteLineIds(iterable $lines): array
    {
        $scheduleItemIds = collect($lines)->pluck('transport_schedule_item_id', 'id')->filter();

        if ($scheduleItemIds->isEmpty()) {
            return [];
        }

        $addedScheduleItemIds = TransportScheduleItem::withTrashed()
            ->whereIn('id', $scheduleItemIds->unique()->values()->all())
            ->whereHas('wasteServiceRequestItem', fn (Builder $query) => $query->withTrashed()->whereNotNull('added_on_site_at'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $scheduleItemIds->filter(fn ($scheduleItemId) => in_array((int) $scheduleItemId, $addedScheduleItemIds, true))->keys()->map(fn ($id) => (int) $id)->values()->all();
    }

    public function originBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origin_branch_id');
    }

    public function generatorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'generator_organization_id');
    }

    /**
     * Spec 012 (D9, D10; revisión de seguridad 2026-11-09, BAJO 6): líneas que
     * NO se puede demostrar que salen del flujo DIRECTO -- cadena, delegada,
     * `flow_type` NULL o una relación faltante. Incluye filas borradas en la
     * cadena línea -> residuo programado -> programación -> solicitud.
     */
    public function scopeNotFromDirectFlow(Builder $query): Builder
    {
        return $query->whereDoesntHave('transportScheduleItem', fn (Builder $query) => $query
            ->withTrashed()
            ->whereHas('transportSchedule', fn (Builder $query) => $query
                ->withTrashed()
                ->whereHas('wasteServiceRequest', fn (Builder $query) => $query
                    ->withTrashed()
                    ->where('flow_type', WasteServiceRequest::FLOW_DIRECT))));
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
