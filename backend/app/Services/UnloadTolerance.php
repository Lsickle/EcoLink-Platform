<?php

namespace App\Services;

use App\Models\BusinessRole;
use App\Models\OrganizationBusinessRole;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 015 (US5, T014, decisión 4, FR-009 a FR-012, research R5): tolerancia
 * de descargue por gestor.
 *
 *   - Vive en `organization_business_roles.unload_tolerance_percent`, en la
 *     fila ACTIVA del rol que trata residuos (`can_treat_waste`), junto a
 *     `operates_in_platform`. NULL se aplica como 0 %.
 *   - Aplicable a un grupo: la del gestor del grupo; si la organización
 *     receptora es otra (delegada o Subgestor), la de la receptora, y
 *     `tolerance_source_organization_id` dice de quién se tomó.
 *   - T014a (aclaración 10): una receptora sin rol que trate residuos (el
 *     Subgestor en la delegada) usa la tolerancia de su fila activa del rol
 *     SUBGESTOR, que configura su ADMINISTRADOR; sin configurar, 0 %.
 *   - Requiere conciliación si |diferencia %| > tolerancia; igual, se acepta.
 *
 * La copia en el grupo al evaluar (FR-012) la hace el servicio de recepción.
 */
final class UnloadTolerance
{
    /** @return array{tolerance_percent: string, tolerance_source_organization_id: int} */
    public static function forGroup(UnloadReceptionGroup $group, int $receivingOrganizationId): array
    {
        $sourceId = $receivingOrganizationId !== (int) $group->gestor_organization_id
            ? $receivingOrganizationId
            : (int) $group->gestor_organization_id;

        return [
            'tolerance_percent' => self::configuredFor($sourceId) ?? '0.00',
            'tolerance_source_organization_id' => $sourceId,
        ];
    }

    /**
     * Tolerancia configurada de la organización: la del rol que trata
     * residuos; si no lo tiene, la del rol SUBGESTOR (T014a). NULL = sin
     * configurar o sin ninguno de los dos roles.
     */
    public static function configuredFor(int $organizationId): ?string
    {
        $value = self::treatingRoleQuery($organizationId)->exists()
            ? self::treatingRoleQuery($organizationId)->value('unload_tolerance_percent')
            : self::subgestorRoleQuery($organizationId)->value('unload_tolerance_percent');

        return $value === null ? null : bcadd((string) $value, '0', 2);
    }

    /** R5: |diferencia %| > tolerancia. La igualdad queda dentro (edge case). */
    public static function exceeds(string $discrepancyPercentage, string $tolerancePercent): bool
    {
        $absolute = str_starts_with($discrepancyPercentage, '-') ? substr($discrepancyPercentage, 1) : $discrepancyPercentage;

        return bccomp($absolute, $tolerancePercent, 2) === 1;
    }

    /** T014a (aclaración 10): rol de negocio del Subgestor, el otro que admite tolerancia. */
    public const SUBGESTOR_ROLE_CODE = 'SUBGESTOR';

    /** T014a: el rol admite tolerancia (trata residuos, o es el del Subgestor). */
    public static function roleAccepts(BusinessRole $role): bool
    {
        return $role->can_treat_waste || $role->code === self::SUBGESTOR_ROLE_CODE;
    }

    /**
     * FR-009 / T014a: el ADMINISTRADOR (no staff, con
     * `organizations.update_unload_tolerance`) de la MISMA organización puede
     * fijar la tolerancia de esa fila activa: rol que admite tolerancia y, si
     * trata residuos, que opere en la plataforma (de referencia: solo staff).
     * La usan el PUT y el GET de tolerancia propia (`can_edit`).
     */
    public static function ownAdminCanEdit(User $actor, int $organizationId, BusinessRole $role, ?OrganizationBusinessRole $row): bool
    {
        return ! $actor->isPlatformStaff()
            && $actor->hasPermission('organizations.update_unload_tolerance')
            && (int) $actor->tenant_organization_id === $organizationId
            && self::roleAccepts($role)
            && $row !== null
            && (bool) $row->is_active
            && ($role->can_treat_waste ? (bool) $row->operates_in_platform : true);
    }

    /** T014a: fila activa del rol SUBGESTOR de la organización. */
    public static function subgestorRoleQuery(int $organizationId): Builder
    {
        return OrganizationBusinessRole::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('business_role_id', BusinessRole::query()->where('code', self::SUBGESTOR_ROLE_CODE)->where('is_active', true)->select('id'));
    }

    /**
     * Fila activa del rol que trata residuos de la organización. T029
     * (hallazgo T8): si tiene varios, gana el rol principal
     * (`is_primary_role`) y después el de menor `business_role_id`, para que
     * la tolerancia sea determinista.
     */
    public static function treatingRoleQuery(int $organizationId): Builder
    {
        return OrganizationBusinessRole::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereIn('business_role_id', BusinessRole::query()->where('can_treat_waste', true)->where('is_active', true)->select('id'))
            ->orderByDesc('is_primary_role')
            ->orderBy('business_role_id');
    }
}
