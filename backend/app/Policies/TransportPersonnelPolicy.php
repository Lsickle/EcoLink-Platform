<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\TransportPersonnel;
use App\Models\User;

/**
 * CRUD de Conductores (`transport_personnel`, extensión 1:1 de `Person` --
 * esquema-bd hallazgo #7). Acceso DUAL, mismo patrón exacto que
 * `VehiclePolicy`/`TransportSchedulePolicy`: platform staff gestiona TODO el
 * personal de transporte de CUALQUIER organización; un admin de tenant (o
 * LOGÍSTICA, solo lectura vía `transport_personnel.read`) gestiona SOLO el
 * de su propia organización -- ver `TransportPersonnel::isAccessibleBy()`.
 *
 * `create()` exige la capacidad `can_transport_waste` (D-PRG-04/RN-090) **o**
 * `can_generate_waste`: spec 009 (decisión 12 del usuario, 2026-11-07,
 * FR-028) -- el Generador registra los conductores propios con los que lleva
 * sus residuos en autotransporte, sin tener la capacidad de transporte que
 * lo haría Subgestor en otras pantallas. Solo cambia AQUÍ: programaciones,
 * rutas y todo lo que identifica a un Subgestor siguen exigiendo
 * `can_transport_waste`.
 */
class TransportPersonnelPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('transport_personnel.read');
    }

    public function view(User $actor, TransportPersonnel $transportPersonnel): bool
    {
        return $actor->hasPermission('transport_personnel.read') && $transportPersonnel->isAccessibleBy($actor);
    }

    public function create(User $actor, ?int $organizationId = null): bool
    {
        if (! $actor->hasPermission('transport_personnel.create')) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId ??= $actor->tenant_organization_id;
        $organization = Organization::query()->find($organizationId);

        return $organization !== null
            && ($organization->hasCapability('can_transport_waste') || $organization->hasCapability('can_generate_waste'));
    }

    public function update(User $actor, TransportPersonnel $transportPersonnel): bool
    {
        return $actor->hasPermission('transport_personnel.update') && $transportPersonnel->isAccessibleBy($actor);
    }
}
