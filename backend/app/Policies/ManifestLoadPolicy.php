<?php

namespace App\Policies;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\TransportRouteStop;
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
    public function view(User $actor, ManifestLoad $manifestLoad, ?ManifestLoadActorContext $context = null): bool
    {
        $context = ManifestLoadActorContext::for($actor, $manifestLoad, $context);

        // Spec 016 (aclaración 7, R7): o un manifiesto que firmó y del que ya salió.
        return $context->hasPermission('manifest_loads.read')
            && $manifestLoad->isAccessibleBy($actor)
            && $context->withinReadScope();
    }

    /**
     * Spec 016 (aclaración 7, FR-012, research R7): manifiesto de un
     * recorrido con la firma del transportador (`DRIVER`, en sitio con
     * `signer_capacity` CONDUCTOR | AUXILIAR) de la persona del actor --
     * la de su ficha ligada (`CollectionRoutePolicy::assignablePersonnel()`,
     * misma persona que la cuenta) --, con el recorrido dentro de la ventana
     * de la tripulación (CONF, EJEC o FIN de los últimos 30 días). Solo da
     * lectura. No mira permisos.
     */
    public static function signedAsPastCrew(User $actor, ManifestLoad $manifestLoad): bool
    {
        if ($manifestLoad->transport_route_stop_id === null) {
            return false;
        }

        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);

        return $personnel !== null
            && $manifestLoad->signatures()
                ->where('signer_role', ManifestLoadSignature::ROLE_DRIVER)
                ->whereNotNull('signer_capacity')
                ->where('person_id', $personnel->person_id)
                ->exists()
            && TransportRouteStop::query()
                ->whereKey($manifestLoad->transport_route_stop_id)
                ->whereIn('transport_route_id', CollectionRoutePolicy::crewWindowRoutes((int) $personnel->organization_id)->select('transport_routes.id'))
                ->exists();
    }

    /**
     * Spec 014 (US3, R7): sin alcance por asignación, true. Con él, el
     * manifiesto debe colgar de una parada (`transport_route_stop_id`) de un
     * recorrido asignado al actor.
     *
     * T070 (aclaración 34): o, sin parada (programación suelta, flujo de la
     * 013), ser de una programación donde la ficha del actor es el conductor
     * o el auxiliar, en CONF, EJEC o FIN; ya firmado, solo durante 30 días
     * desde `signed_at` (aclaración 27, misma constante que el recorrido).
     */
    public static function withinAssignment(User $actor, ManifestLoad $manifestLoad, ?ManifestLoadActorContext $context = null): bool
    {
        return ManifestLoadActorContext::for($actor, $manifestLoad, $context)->withinAssignment();
    }

    /**
     * Spec 014 (US6, T073, aclaración 39): el actor es la tripulación del
     * manifiesto -- tiene el rol Conductor/Auxiliar
     * (`transport_routes.read_assigned`) y su ficha ligada (de su misma
     * persona, M1) es el conductor o el auxiliar del recorrido o (aclaración
     * 40) de la programación suelta. Vale aunque además tenga LOGÍSTICA o
     * ADMINISTRADOR: entonces firma en sitio como tripulación; en lo demás
     * actúa como Logística.
     */
    public static function isCrewOf(User $actor, ManifestLoad $manifestLoad, ?ManifestLoadActorContext $context = null): bool
    {
        return ManifestLoadActorContext::for($actor, $manifestLoad, $context)->isCrew();
    }

    /**
     * Asignación por ficha al recorrido o a la programación suelta del
     * manifiesto. No mira permisos. Memorizada por `ManifestLoadActorContext`.
     */
    public static function isAssignedToManifest(User $actor, ManifestLoad $manifestLoad): bool
    {
        if ($manifestLoad->transport_route_stop_id === null) {
            $schedule = $manifestLoad->transportSchedule()->first();

            return $schedule !== null
                && ($manifestLoad->signed_at === null || $manifestLoad->signed_at->greaterThanOrEqualTo(CollectionRoutePolicy::assignedFinishedCutoff()))
                && CollectionRoutePolicy::isAssignedToSchedule($actor, $schedule);
        }

        $route = $manifestLoad->collectionRoute();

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
     * Spec 014 (US6, T067 y T068, aclaraciones 31 y 32) sobre la 013, para
     * los manifiestos de un recorrido:
     *   - en sitio: SOLO el Conductor/Auxiliar asignado al recorrido, los dos
     *     roles; Logística y ADMINISTRADOR ya no firman en sitio;
     *   - remota del transportador: SOLO ADMINISTRADOR o LOGÍSTICA del
     *     transportador y SOLO en un manifiesto de reemplazo o (spec 016,
     *     aclaración 5) generado antes de un tramo de reasignación;
     *   - remota del encargado: sin cambios (usuario del Generador).
     * T070 (aclaración 34): los manifiestos sin recorrido siguen la misma
     * regla con el conductor o el auxiliar de la programación suelta.
     *
     * Spec 013 (FR-020, research R3.6, P9). Reemplaza al antiguo `sign()`:
     *   - en sitio: `manifest_loads.sign` en la organización que programa
     *     (`carrier_organization_id`) -> los dos roles (el personal de EcoLink no firma, M1);
     *   - remota: `manifest_loads.sign` en la organización Generadora dueña de
     *     la sede -> SOLO `GENERATOR_REPRESENTATIVE`; el conductor firma solo
     *     en sitio (DRIVER -> false);
     *   - cualquier otra organización (otro Generador del mismo recorrido, la
     *     planta, el Gestor de la cadena) -> false.
     */
    public function recordSignature(User $actor, ManifestLoad $manifestLoad, string $role, ?ManifestLoadActorContext $context = null): bool
    {
        $context = ManifestLoadActorContext::for($actor, $manifestLoad, $context);

        if (! $context->hasPermission('manifest_loads.sign') || ! in_array($role, ManifestLoadSignature::ROLES, true)) {
            return false;
        }

        // Cuarta ronda (M1, decisión del usuario 2026-11-10): el personal de
        // EcoLink ve, descarga y reenvía, pero no firma en ningún rol.
        if ($actor->isPlatformStaff()) {
            return false;
        }

        // Spec 014 (US3, T037, R7): el Conductor/Auxiliar firma (encargado en
        // sitio o transportador) solo en los manifiestos de sus recorridos.
        if (! $context->withinAssignment()) {
            return false;
        }

        $tenantId = $actor->tenant_organization_id;

        if ($tenantId !== null && $manifestLoad->carrier_organization_id === $tenantId) {
            // Spec 014 (US6, T067, aclaración 31): en sitio firma SOLO el
            // conductor o el auxiliar del recorrido (`withinAssignment` ya
            // exigió que esté asignado), los dos roles. T070 (aclaración 34):
            // igual en la programación suelta, con su conductor o auxiliar.
            // T073 (aclaración 39): también el usuario que, además de
            // LOGÍSTICA o ADMINISTRADOR, es el conductor o el auxiliar
            // asignado de ESTE manifiesto.
            if ($context->seesOnlyAssigned() || $context->isCrew()) {
                return true;
            }

            // T068 (aclaración 32): Logística o ADMINISTRADOR, solo el
            // transportador, de forma remota y solo en un reemplazo. Un
            // manifiesto sin recorrido nunca es reemplazo (la corrección
            // `voidAndReplace` es de recorrido), así que ahí Logística -> 403.
            // Spec 016 (aclaración 5, R6): o en uno generado antes de un
            // transbordo o de un cambio de tripulación del recorrido.
            return $role === ManifestLoadSignature::ROLE_DRIVER
                && $context->isCarrierManager()
                && $context->allowsRemoteCarrierSignature();
        }

        return $role === ManifestLoadSignature::ROLE_REPRESENTATIVE
            && $tenantId !== null
            && $manifestLoad->generatorOrganizationId() === $tenantId;
    }

    /**
     * Spec 014 (US6, T068): Logística o ADMINISTRADOR del transportador que
     * intenta la firma remota del transportador en un manifiesto ORIGINAL de
     * recorrido (spec 016, aclaración 5: que tampoco se generó antes de un
     * transbordo o cambio de tripulación). El servicio responde 422 `REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED`
     * (en vez del 403 genérico) para que la web explique por qué.
     */
    public static function remoteCarrierSignatureOnOriginal(User $actor, ManifestLoad $manifestLoad, string $role, ?ManifestLoadActorContext $context = null): bool
    {
        $context = ManifestLoadActorContext::for($actor, $manifestLoad, $context);

        return $role === ManifestLoadSignature::ROLE_DRIVER
            && ! $actor->isPlatformStaff()
            && $context->hasPermission('manifest_loads.sign')
            && $actor->tenant_organization_id !== null
            && $manifestLoad->carrier_organization_id === $actor->tenant_organization_id
            && $manifestLoad->transport_route_stop_id !== null
            && ! $context->seesOnlyAssigned()
            && $context->isCarrierManager()
            // Spec 016 (aclaración 5, R6): ni reemplazo ni generado antes de un tramo de reasignación.
            && ! $context->allowsRemoteCarrierSignature()
            // T073 (aclaración 39): si es la tripulación del manifiesto, firma en sitio.
            && ! $context->isCrew();
    }

    /** Spec 014 (T068, aclaración 32): "Logística" = ADMINISTRADOR o LOGÍSTICA. */
    public static function isCarrierManager(User $actor): bool
    {
        return $actor->hasRole('LOGÍSTICA') || $actor->hasRole('ADMINISTRADOR');
    }

    /**
     * Roles que el actor podría firmar (contracts `permissions.signable_roles`).
     *
     * @return list<string>
     */
    public function signableRoles(User $actor, ManifestLoad $manifestLoad, ?ManifestLoadActorContext $context = null): array
    {
        $context = ManifestLoadActorContext::for($actor, $manifestLoad, $context);

        return array_values(array_filter(ManifestLoadSignature::ROLES, fn (string $role) => $this->recordSignature($actor, $manifestLoad, $role, $context)));
    }

    /** Spec 013 (FR-017, P7): reenvío del correo. El Generador no reenvía. */
    public function resend(User $actor, ManifestLoad $manifestLoad, ?ManifestLoadActorContext $context = null): bool
    {
        return ManifestLoadActorContext::for($actor, $manifestLoad, $context)->hasPermission('manifest_loads.update')
            && ($actor->isPlatformStaff() || $manifestLoad->carrier_organization_id === $actor->tenant_organization_id);
    }

    /** Spec 013 (FR-022): listado de manifiestos con conservación vencida. */
    public function viewRetentionExpired(User $actor): bool
    {
        return $actor->isPlatformStaff() && $actor->hasPermission('manifest_loads.read');
    }
}
