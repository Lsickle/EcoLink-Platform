<?php

namespace App\Policies;

use App\Models\PackagingCondition;
use App\Models\User;

/**
 * Catálogo "Estados del Embalaje" (PROVISIONAL, ver AVISO en
 * PackagingConditionSeeder), global -- sin `tenant_organization_id`.
 * `packaging_conditions.manage` cubre create/update/activate/deactivate,
 * mismo criterio que `branch_types.manage`/`hazard_characteristics.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class PackagingConditionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('packaging_conditions.read');
    }

    public function view(User $actor, PackagingCondition $packagingCondition): bool
    {
        return $actor->hasPermission('packaging_conditions.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('packaging_conditions.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, PackagingCondition $packagingCondition): bool
    {
        return $actor->hasPermission('packaging_conditions.manage') && $actor->isPlatformStaff();
    }

    public function delete(User $actor, PackagingCondition $packagingCondition): bool
    {
        return $actor->hasPermission('packaging_conditions.manage') && $actor->isPlatformStaff();
    }
}
