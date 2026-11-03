<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VehicleType;

/**
 * Catálogo "Tipos de Vehículo" (PROVISIONAL, ver AVISO en
 * VehicleTypeSeeder), global -- sin `tenant_organization_id`.
 * `vehicle_types.manage` cubre create/update/activate/deactivate, mismo
 * criterio que `branch_types.manage`/`hazard_characteristics.manage`.
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class VehicleTypePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('vehicle_types.read');
    }

    public function view(User $actor, VehicleType $vehicleType): bool
    {
        return $actor->hasPermission('vehicle_types.read');
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('vehicle_types.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, VehicleType $vehicleType): bool
    {
        return $actor->hasPermission('vehicle_types.manage') && $actor->isPlatformStaff();
    }

    public function delete(User $actor, VehicleType $vehicleType): bool
    {
        return $actor->hasPermission('vehicle_types.manage') && $actor->isPlatformStaff();
    }
}
