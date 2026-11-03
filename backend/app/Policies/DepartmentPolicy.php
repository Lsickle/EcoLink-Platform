<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\User;

/**
 * Catálogo geográfico de referencia (DANE), global -- ver `CountryPolicy`
 * para el criterio completo (mismo patrón exacto, catálogo hermano del
 * siguiente nivel de la jerarquía país->departamento->municipio->localidad).
 *
 * Catálogos globales gestionados solo por EcoLink (decisión del usuario,
 * 2026-11-03): toda ESCRITURA (create/update/delete -- `update` también
 * gatea activate/deactivate) exige ADEMÁS `isPlatformStaff()`, mismo
 * patrón que `TreatmentPolicy`. El rol ADMINISTRADOR (con `.manage`)
 * también lo tienen los admins de organizaciones cliente, así que el
 * permiso solo no basta. La LECTURA (`.read`) queda sin cambios: los
 * formularios de todas las organizaciones usan estos catálogos.
 */
class DepartmentPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('geography.read');
    }

    public function view(User $actor, Department $department): bool
    {
        return $actor->hasPermission('geography.read');
    }

    public function update(User $actor, Department $department): bool
    {
        return $actor->hasPermission('geography.manage') && $actor->isPlatformStaff();
    }
}
