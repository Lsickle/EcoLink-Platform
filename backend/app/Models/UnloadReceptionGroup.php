<?php

namespace App\Models;

use App\Policies\ConciliationPolicy;
use Database\Factories\UnloadReceptionGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Spec 015 (data-model §2, decisión 1, research R2, R3 y R5): lo que va a
 * bordo para la planta del punto con un mismo tratamiento y gestor.
 *
 * Lo que arma `UnloadReceptionBuilder` (tratamiento, gestor, conteos y peso
 * cargado) va en $fillable. Lo declarado, lo recibido, la diferencia, la
 * tolerancia copiada (FR-012) y las marcas de conciliación y de pendiente de
 * descargue solo los escribe el servicio de recepción con forceFill.
 */
#[Fillable([
    'unload_reception_id', 'treatment_id', 'gestor_organization_id', 'waste_count', 'generator_count',
    'loaded_weight_kg', 'missing_weight_count',
])]
class UnloadReceptionGroup extends Model
{
    /** @use HasFactory<UnloadReceptionGroupFactory> */
    use HasFactory;

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'missing_weight_count' => 0,
        'remaining_kg' => '0.000',
        'requires_conciliation' => false,
        'pending_unload' => false,
    ];

    protected function casts(): array
    {
        return [
            'waste_count' => 'integer',
            'generator_count' => 'integer',
            'missing_weight_count' => 'integer',
            'loaded_weight_kg' => 'decimal:3',
            'declared_unload_kg' => 'decimal:3',
            'remaining_kg' => 'decimal:3',
            'received_weight_kg' => 'decimal:3',
            'discrepancy_kg' => 'decimal:3',
            'discrepancy_percentage' => 'decimal:2',
            'tolerance_percent' => 'decimal:2',
            'requires_conciliation' => 'boolean',
            'pending_unload' => 'boolean',
        ];
    }

    public function reception(): BelongsTo
    {
        return $this->belongsTo(UnloadReception::class, 'unload_reception_id');
    }

    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    public function gestorOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'gestor_organization_id');
    }

    public function toleranceSourceOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'tolerance_source_organization_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(UnloadReceptionGroupItem::class);
    }

    /** Spec 028 (research R1, FR-001): cómo lo maneja el gestor (agrupado o por residuo); solo en recepciones PLATFORM cerradas. */
    public function handling(): HasOne
    {
        return $this->hasOne(ReceptionGroupHandling::class);
    }

    /** Spec 028 (research R1): lotes recibidos del grupo (uno si es agrupado, uno por ítem si no). */
    public function lots(): HasMany
    {
        return $this->hasMany(ReceivedLot::class);
    }

    /** Spec 019 (FR-001): a lo sumo una conciliación por grupo (UNIQUE). */
    public function conciliation(): HasOne
    {
        return $this->hasOne(Conciliation::class);
    }

    /**
     * Spec 019 (research R10): cantidad conciliada del grupo, el único punto
     * que leerá la distribución de pesos. Lo recibido si el grupo no requiere
     * conciliación; lo acordado si su conciliación está acordada (un 0
     * acordado vale); null mientras esté pendiente.
     */
    public function conciliatedWeightKg(): ?string
    {
        if (! $this->requires_conciliation) {
            return $this->received_weight_kg;
        }

        $conciliation = $this->conciliation;

        return $conciliation?->isAgreed() ? $conciliation->agreed_quantity_kg : null;
    }

    /**
     * Spec 019 (research R4): grupos que el actor puede ver para conciliar.
     * Con `conciliations.read`, los de recepciones cuya transportadora
     * (`unload_receptions.tenant_organization_id`) o receptora sea su
     * organización; el staff con el permiso, todos.
     *
     * Gestor de referencia (H2, research R4, decisión del usuario
     * 2026-11-22): el lado receptor solo ve las recepciones `mode = PLATFORM`.
     * En una EXTERNAL solo ven la transportadora y el staff, igual que en
     * `UnloadReception::scopeVisibleToPlant`. Definición única en
     * `ConciliationPolicy::applyVisibility()`/`partiesClause()`.
     *
     * @param  Builder<UnloadReceptionGroup>  $query
     */
    public function scopeVisibleTo(Builder $query, User $actor): void
    {
        ConciliationPolicy::applyVisibility($query, $actor, fn (Builder $query, int $organizationId) => $query->whereHas(
            'reception',
            fn (Builder $reception) => ConciliationPolicy::partiesClause(
                $reception, $organizationId, 'tenant_organization_id', 'receiving_organization_id',
                fn (Builder $receiver) => $receiver->where('mode', UnloadReception::MODE_PLATFORM),
            ),
        ));
    }

    /**
     * Spec 019 (FR-020, pestaña "Por conciliar"): fuera de tolerancia, con la
     * recepción CLOSED, sin conciliación y visibles para el actor.
     *
     * @param  Builder<UnloadReceptionGroup>  $query
     */
    public function scopeAwaitingConciliationFor(Builder $query, User $actor): void
    {
        $query->visibleTo($actor)
            ->where('requires_conciliation', true)
            ->whereHas('reception', fn (Builder $reception) => $reception->where('status', UnloadReception::STATUS_CLOSED))
            ->doesntHave('conciliation');
    }
}
