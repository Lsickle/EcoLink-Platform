<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteCategory;

/**
 * Catálogo "Categoría de Residuo", global -- sin `tenant_organization_id`.
 * `waste_categories.manage` cubre create/update/activate/deactivate, mismo
 * criterio que `branch_types.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class WasteCategoryPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('waste_categories.read');
    }

    public function view(User $actor, WasteCategory $wasteCategory): bool
    {
        return $actor->hasPermission('waste_categories.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('waste_categories.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, WasteCategory $wasteCategory): bool
    {
        return $actor->hasPermission('waste_categories.manage') && $actor->isPlatformStaff();
    }

    public function delete(User $actor, WasteCategory $wasteCategory): bool
    {
        return $actor->hasPermission('waste_categories.manage') && $actor->isPlatformStaff();
    }
}
