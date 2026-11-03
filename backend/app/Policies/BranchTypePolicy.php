<?php

namespace App\Policies;

use App\Models\BranchType;
use App\Models\User;

/**
 * Catálogo "Tipos de Sede", global -- sin `tenant_organization_id`
 * (`branch_types` no tiene esa columna, a diferencia de `waste_streams`/
 * `un_codes`). `branch_types.manage` cubre create/update/activate/deactivate,
 * mismo criterio de simplicidad que `waste_streams.manage`/`un_codes.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class BranchTypePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('branch_types.read');
    }

    public function view(User $actor, BranchType $branchType): bool
    {
        return $actor->hasPermission('branch_types.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('branch_types.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, BranchType $branchType): bool
    {
        return $actor->hasPermission('branch_types.manage') && $actor->isPlatformStaff();
    }

    public function delete(User $actor, BranchType $branchType): bool
    {
        return $actor->hasPermission('branch_types.manage') && $actor->isPlatformStaff();
    }
}
