<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Spec 026 (research R5; FR-012, FR-013; Clarification 8): quién ve y quién
 * diseña las áreas de almacenamiento de una sede. Una sola policy sobre la
 * sede: pisos, áreas y espacios heredan la decisión de la sede a la que
 * pertenecen (desvío del plan, que nombraba `StorageFloorPolicy` y
 * `StorageAreaPolicy`).
 *
 *   1. La sede es de una organización gestora o subgestora
 *      (`Organization::canEvaluateTreatments()`); si no, 404 para todos,
 *      también el staff (FR-013).
 *   2. Perspectiva: miembro (no staff) de la organización dueña de la sede, o
 *      staff de EcoLink. Cualquier otro usuario recibe el 404 idéntico
 *      (`denyAsNotFound`), aunque tenga los permisos.
 *   3. Ver exige `storage_areas.read`; diseñar, `storage_areas.manage`
 *      (ADMINISTRADOR; OPERACIONES y TECNICO_AMBIENTAL solo leen). Sin el
 *      permiso, 403.
 *   4. Una sede inactiva queda en solo lectura (edge case de la spec): 403 al
 *      diseñar.
 *   5. Spec 027 (revisión B1): si la organización dueña está inactiva, sus
 *      miembros reciben el 404 (como en Tratamientos); el staff sigue viendo.
 */
class StorageLayoutPolicy
{
    public const READ_PERMISSION = 'storage_areas.read';

    public const MANAGE_PERMISSION = 'storage_areas.manage';

    public const NOT_FOUND_MESSAGE = 'El recurso no existe.';

    public static function view(User $actor, Branch $branch): Response
    {
        if (! self::isVisible($actor, $branch)) {
            return Response::denyAsNotFound(self::NOT_FOUND_MESSAGE);
        }

        return $actor->hasPermission(self::READ_PERMISSION)
            ? Response::allow()
            : Response::deny('No puede consultar las áreas de almacenamiento.');
    }

    public static function manage(User $actor, Branch $branch): Response
    {
        if (! self::isVisible($actor, $branch)) {
            return Response::denyAsNotFound(self::NOT_FOUND_MESSAGE);
        }

        if (! $actor->hasPermission(self::MANAGE_PERMISSION)) {
            return Response::deny('Solo puede consultar las áreas de almacenamiento de esta sede.');
        }

        return $branch->is_active
            ? Response::allow()
            : Response::deny('La sede está inactiva: su diseño queda en solo lectura.');
    }

    /** Visible = sede de gestor o subgestor, y el actor es de su organización o staff. Memo por petición. */
    private static function isVisible(User $actor, Branch $branch): bool
    {
        if (! $actor->isPlatformStaff() && (int) $actor->tenant_organization_id !== (int) $branch->organization_id) {
            return false;
        }

        $attributes = request()->attributes;
        $staff = $actor->isPlatformStaff() ? 'staff' : 'member';
        $key = "storage_layout.eligible.{$branch->organization_id}.{$staff}";

        if (! $attributes->has($key)) {
            $organization = $branch->organization;
            // Spec 027, revisión B1: los miembros de una organización inactiva no ven ni
            // operan su almacenamiento (como Tratamientos); el staff sí lo consulta.
            $attributes->set($key, $organization !== null && $organization->canEvaluateTreatments()
                && ($actor->isPlatformStaff() || $organization->is_active === true));
        }

        return $attributes->get($key);
    }
}
