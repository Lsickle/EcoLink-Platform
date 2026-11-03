<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteStream;

/**
 * Módulo Residuos, catálogo "Corrientes de Residuos" (Y/A) -- a diferencia
 * de PermissionPolicy (catálogo de solo lectura), aquí SÍ hay
 * create/update/activate/deactivate/import reales (waste_streams.manage).
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 * Aplica a filas globales Y de tenant: las organizaciones ya no crean
 * filas propias. La importación CSV queda cubierta: `import()` exige
 * `create` y, por fila existente, `update`.
 */
class WasteStreamPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('waste_streams.read');
    }

    public function view(User $actor, WasteStream $wasteStream): bool
    {
        return $actor->hasPermission('waste_streams.read') && $wasteStream->isAccessibleBy($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('waste_streams.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, WasteStream $wasteStream): bool
    {
        return $actor->hasPermission('waste_streams.manage') && $actor->isPlatformStaff() && $wasteStream->isAccessibleBy($actor);
    }

    public function delete(User $actor, WasteStream $wasteStream): bool
    {
        return $actor->hasPermission('waste_streams.manage') && $actor->isPlatformStaff() && $wasteStream->isAccessibleBy($actor);
    }
}
