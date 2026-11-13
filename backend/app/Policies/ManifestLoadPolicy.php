<?php

namespace App\Policies;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\TransportSchedule;
use App\Models\User;

/**
 * Módulo Manifiesto de Cargue, Fase 3. Acceso dual NO simétrico (punto 8 del
 * enunciado de esta tarea, mismo criterio que `ServiceRequestPolicy`): AMBOS
 * lados de la operación (`carrier_organization_id` -- el Gestor/actor que
 * programó el transporte -- y la organización Generadora dueña de
 * `generator_branch_id`) pueden VER el manifiesto, pero solo el lado
 * transportador (carrier) puede crear/generar/transicionar/cancelar. El
 * Generador tiene solo lectura + firmar como `generator_signer_person_id`
 * (`sign()`, ver `ManifestLoadSignatureService::assertActorCanSign()` para
 * el anti-IDOR fino por tipo de firmante).
 */
class ManifestLoadPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('manifest_loads.read');
    }

    /**
     * Spec 014 (US3, T037, FR-022, FR-023, research R7): el Conductor/Auxiliar
     * (`CollectionRoutePolicy::seesOnlyAssigned()`) solo ve -- y descarga --
     * los manifiestos de un recorrido donde está asignado.
     */
    public function view(User $actor, ManifestLoad $manifestLoad): bool
    {
        return $actor->hasPermission('manifest_loads.read')
            && $manifestLoad->isAccessibleBy($actor)
            && self::withinAssignment($actor, $manifestLoad);
    }

    /**
     * Spec 014 (US3, R7): sin alcance por asignación, true. Con él, el
     * manifiesto debe colgar de una parada (`transport_route_stop_id`) de un
     * recorrido asignado al actor; los del flujo viejo (sin parada), nunca.
     */
    public static function withinAssignment(User $actor, ManifestLoad $manifestLoad): bool
    {
        if (! CollectionRoutePolicy::seesOnlyAssigned($actor)) {
            return true;
        }

        $route = $manifestLoad->transportRouteStop()->first()?->transportRoute()->first();

        return $route !== null && CollectionRoutePolicy::isAssignedTo($actor, $route);
    }

    /**
     * Solo la organización que programó el transporte (dueña de
     * `$transportSchedule`, la misma que quedará como `carrier_organization_id`
     * del manifiesto) puede crear el manifiesto derivado de esa programación
     * -- o platform staff.
     */
    public function create(User $actor, TransportSchedule $transportSchedule): bool
    {
        if (! $actor->hasPermission('manifest_loads.create')) {
            return false;
        }

        return $actor->isPlatformStaff() || $transportSchedule->organization_id === $actor->tenant_organization_id;
    }

    /**
     * Cubre `generate()`/`startTransit()` -- SOLO el lado transportador
     * (`carrier_organization_id`, dueño del manifiesto) puede disparar estas
     * transiciones humanas, nunca el Generador (que solo lee/firma). No
     * alcanzable en un estado FINAL (`Closed`/`Cancelled` -- ninguno de los
     * dos se alcanza en este lote, pero se deja la guarda para cuando el
     * futuro `manifest_unloads` reutilice el mismo catálogo).
     */
    public function manage(User $actor, ManifestLoad $manifestLoad): bool
    {
        return $actor->hasPermission('manifest_loads.update')
            && ($actor->isPlatformStaff() || $manifestLoad->carrier_organization_id === $actor->tenant_organization_id)
            && ! $manifestLoad->manifestStatus?->is_final;
    }

    public function cancel(User $actor, ManifestLoad $manifestLoad): bool
    {
        return $actor->hasPermission('manifest_loads.cancel')
            && ($actor->isPlatformStaff() || $manifestLoad->carrier_organization_id === $actor->tenant_organization_id)
            && ! $manifestLoad->manifestStatus?->is_final;
    }

    /**
     * Spec 013 (FR-020, research R3.6, P9). Reemplaza al antiguo `sign()`:
     *   - en sitio: `manifest_loads.sign` en la organización que programa
     *     (`carrier_organization_id`) -> los dos roles (el personal de EcoLink no firma, M1);
     *   - remota: `manifest_loads.sign` en la organización Generadora dueña de
     *     la sede -> SOLO `GENERATOR_REPRESENTATIVE`; el conductor firma solo
     *     en sitio (DRIVER -> false);
     *   - cualquier otra organización (otro Generador del mismo recorrido, la
     *     planta, el Gestor de la cadena) -> false.
     */
    public function recordSignature(User $actor, ManifestLoad $manifestLoad, string $role): bool
    {
        if (! $actor->hasPermission('manifest_loads.sign') || ! in_array($role, ManifestLoadSignature::ROLES, true)) {
            return false;
        }

        // Cuarta ronda (M1, decisión del usuario 2026-11-10): el personal de
        // EcoLink ve, descarga y reenvía, pero no firma en ningún rol.
        if ($actor->isPlatformStaff()) {
            return false;
        }

        // Spec 014 (US3, T037, R7): el Conductor/Auxiliar firma (encargado en
        // sitio o conductor) solo en los manifiestos de sus recorridos.
        if (! self::withinAssignment($actor, $manifestLoad)) {
            return false;
        }

        $tenantId = $actor->tenant_organization_id;

        if ($tenantId !== null && $manifestLoad->carrier_organization_id === $tenantId) {
            return true;
        }

        return $role === ManifestLoadSignature::ROLE_REPRESENTATIVE
            && $tenantId !== null
            && $manifestLoad->generatorOrganizationId() === $tenantId;
    }

    /**
     * Roles que el actor podría firmar (contracts `permissions.signable_roles`).
     *
     * @return list<string>
     */
    public function signableRoles(User $actor, ManifestLoad $manifestLoad): array
    {
        return array_values(array_filter(ManifestLoadSignature::ROLES, fn (string $role) => $this->recordSignature($actor, $manifestLoad, $role)));
    }

    /** Spec 013 (FR-017, P7): reenvío del correo. El Generador no reenvía. */
    public function resend(User $actor, ManifestLoad $manifestLoad): bool
    {
        return $actor->hasPermission('manifest_loads.update')
            && ($actor->isPlatformStaff() || $manifestLoad->carrier_organization_id === $actor->tenant_organization_id);
    }

    /** Spec 013 (FR-022): listado de manifiestos con conservación vencida. */
    public function viewRetentionExpired(User $actor): bool
    {
        return $actor->isPlatformStaff() && $actor->hasPermission('manifest_loads.read');
    }
}
