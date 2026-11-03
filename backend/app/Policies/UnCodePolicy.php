<?php

namespace App\Policies;

use App\Models\UnCode;
use App\Models\User;

/**
 * Catálogo de Códigos ONU de transporte -- mismo patrón que
 * WasteStreamPolicy (un_codes.manage cubre create/update/activate/
 * deactivate/import).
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
class UnCodePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('un_codes.read');
    }

    public function view(User $actor, UnCode $unCode): bool
    {
        return $actor->hasPermission('un_codes.read') && $unCode->isAccessibleBy($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('un_codes.manage') && $actor->isPlatformStaff();
    }

    public function update(User $actor, UnCode $unCode): bool
    {
        return $actor->hasPermission('un_codes.manage') && $actor->isPlatformStaff() && $unCode->isAccessibleBy($actor);
    }

    public function delete(User $actor, UnCode $unCode): bool
    {
        return $actor->hasPermission('un_codes.manage') && $actor->isPlatformStaff() && $unCode->isAccessibleBy($actor);
    }
}
