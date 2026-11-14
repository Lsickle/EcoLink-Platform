<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;

// esquema-bd: organization_business_roles. UNIQUE(organization_id, business_role_id).
//
// AVISO (hallazgo Alto, especialista-seguridad 2026-07-14): este pivote NO
// usa SoftDeletes -- BelongsToMany::wherePivot()/withPivot() de Laravel no
// aplica automáticamente el global scope de SoftDeletes de un pivote
// personalizado, así que un ->delete() (soft) sobre esta tabla NO revocaría
// realmente una capacidad frente a Organization::hasCapability() (que no
// filtra por deleted_at). El único mecanismo de revocación soportado es
// `is_active=false` -- es lo único que usan AssignBusinessRoleCommand y los
// tests. No reactivar SoftDeletes aquí sin resolver ese hueco de control de
// acceso primero.
class OrganizationBusinessRole extends Pivot
{
    use AsPivot, HasUuid;

    protected $table = 'organization_business_roles';

    public $incrementing = true;

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'is_active' => 'boolean',
            // esquema-bd (2026-09-28): tipo de negocio primario de la
            // organización -- ver Organization::primaryBusinessRole().
            'is_primary_role' => 'boolean',
            // Fase 2 (2026-08-15): solo significa algo cuando el rol de
            // negocio tiene `can_treat_waste` -- ver la migracion.
            'operates_in_platform' => 'boolean',
            // Spec 015 (FR-009, R5): tolerancia de peso del gestor; NULL se aplica como 0 %.
            'unload_tolerance_percent' => 'decimal:2',
        ];
    }
}
