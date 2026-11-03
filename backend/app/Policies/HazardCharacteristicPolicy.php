<?php

namespace App\Policies;

use App\Models\HazardCharacteristic;
use App\Models\User;

/**
 * Catálogo "Características de Peligrosidad", global -- sin
 * `tenant_organization_id`. `hazard_characteristics.manage` cubre
 * create/update/activate/deactivate, mismo criterio que
 * `branch_types.manage`/`waste_streams.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class HazardCharacteristicPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('hazard_characteristics.read');
    }

    public function view(User $actor, HazardCharacteristic $hazardCharacteristic): bool
    {
        return $actor->hasPermission('hazard_characteristics.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('hazard_characteristics.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, HazardCharacteristic $hazardCharacteristic): bool
    {
        return $actor->hasPermission('hazard_characteristics.manage') && $actor->isPlatformStaff();
    }

    public function delete(User $actor, HazardCharacteristic $hazardCharacteristic): bool
    {
        return $actor->hasPermission('hazard_characteristics.manage') && $actor->isPlatformStaff();
    }
}
