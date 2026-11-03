<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteOperationalStatus;

/**
 * Catálogo "Estado Operativo de Residuo", global -- sin
 * `tenant_organization_id`. `waste_operational_statuses.manage` cubre
 * create/update/activate/deactivate, mismo criterio que
 * `branch_types.manage`/`physical_states.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class WasteOperationalStatusPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('waste_operational_statuses.read');
    }

    public function view(User $actor, WasteOperationalStatus $wasteOperationalStatus): bool
    {
        return $actor->hasPermission('waste_operational_statuses.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('waste_operational_statuses.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, WasteOperationalStatus $wasteOperationalStatus): bool
    {
        return $actor->hasPermission('waste_operational_statuses.manage') && $actor->isPlatformStaff();
    }
}
