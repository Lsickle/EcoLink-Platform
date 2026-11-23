<?php

namespace App\Policies;

use App\Models\Conciliation;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Services\ConciliationWorkflowService;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 019 (research R3 y R4): quién ve y quién actúa en una conciliación de
 * pesos.
 *
 * Doble control (R2): esta policy valida la parte, el turno, que la
 * organización esté activa (patrón `AssertsBulkImportOrganizationsActive`,
 * spec 018), que el actor no sea staff y que tenga un rol de la transición
 * OPEN -> AGREED (`ConciliationWorkflowService::actorMayAgree()`); el motor
 * vuelve a validar el rol al transicionar. Conciliar es una tarea administrativa
 * posterior al recorrido: la hacen los usuarios de la organización con el
 * permiso, no la tripulación (no se usa `CollectionRoutePolicy::execute()`).
 *
 * Partes (R3): transportadora = `unload_receptions.tenant_organization_id`;
 * receptora = `unload_receptions.receiving_organization_id`. Una sola parte
 * si la recepción es EXTERNAL o las dos coinciden; ahí actúa la
 * transportadora.
 */
class ConciliationPolicy
{
    public const READ_PERMISSION = 'conciliations.read';

    public const MANAGE_PERMISSION = 'conciliations.manage';

    /**
     * R4: las dos partes con `conciliations.read`, o el staff con el permiso.
     * Espejo en memoria de {@see self::applyVisibility()} (`Conciliation::
     * scopeVisibleTo()`); `ConciliationVisibilityTest` cruza los dos.
     */
    public function view(User $actor, Conciliation $conciliation): bool
    {
        return $actor->hasPermission(self::READ_PERMISSION) && self::isPartyOrStaff($actor, $conciliation);
    }

    /**
     * Si el actor es parte (o staff), sin mirar el permiso: decide entre el
     * 403 (parte sin `conciliations.read`) y el 404 idéntico (H6). El lado
     * receptor solo si la recepción es PLATFORM (H2, gestor de referencia):
     * en una EXTERNAL solo son parte la transportadora y el staff.
     *
     * Espejo en memoria de {@see self::partiesClause()}: si cambia uno, cambia
     * el otro (lo verifica `ConciliationVisibilityTest`).
     */
    public static function isPartyOrStaff(User $actor, Conciliation $conciliation): bool
    {
        if ($actor->isPlatformStaff() || self::isMemberOf($actor, $conciliation->carrier_organization_id)) {
            return true;
        }

        return self::isMemberOf($actor, $conciliation->receiving_organization_id)
            && $conciliation->reception?->isPlatform() === true;
    }

    /**
     * R4: aceptar o contraproponer. Bilateral: la organización a la que le
     * toca (`awaiting_organization_id`; NULL al estar acordada). Una sola
     * parte: la transportadora. El servicio vuelve a verificar el estado y el
     * turno con el bloqueo de la fila (R5, 409 `CONCILIATION_CHANGED`).
     */
    public function act(User $actor, Conciliation $conciliation): bool
    {
        if (! self::canManage($actor)) {
            return false;
        }

        $actingOrganizationId = $conciliation->isSingleParty()
            ? $conciliation->carrier_organization_id
            : $conciliation->awaiting_organization_id;

        return $actingOrganizationId !== null && $actor->tenant_organization_id === $actingOrganizationId;
    }

    /**
     * R4/R5 (FR-006, FR-019): puede intentar aceptar o contraproponer en una
     * conciliación BILATERAL: `conciliations.manage`, no staff, organización
     * activa y miembro de una de las dos partes. A diferencia de `act()`, NO
     * mira el turno ni el estado: el servicio los revisa dentro de la
     * transacción, con la fila bloqueada, en este orden: primero el 409
     * `CONCILIATION_CHANGED` (ya acordada o `proposal_uuid` que no es el
     * pendiente) y luego el 403 si el turno es de la otra organización. Así
     * el perdedor de una carrera recibe 409 y quien simplemente no está en
     * turno, 403. `act()` (con el turno) sigue sirviendo para los
     * `permissions` del detalle.
     */
    public function respond(User $actor, Conciliation $conciliation): bool
    {
        return self::canManage($actor)
            && ! $conciliation->isSingleParty()
            && self::isMemberOf($actor, $conciliation->carrier_organization_id, $conciliation->receiving_organization_id);
    }

    /**
     * R3/R4 (Clarifications 2–3): abrir una conciliación bilateral. Cualquiera
     * de las dos partes; los grupos de una sola parte se registran con
     * `registerSingleParty()`. Que el grupo requiera conciliación, que la
     * recepción esté cerrada y que no exista otra los valida el servicio.
     */
    public function open(User $actor, UnloadReceptionGroup $group): bool
    {
        $reception = $group->reception;

        if ($reception === null || ! self::canManage($actor) || self::isSingleParty($reception)) {
            return false;
        }

        return self::isMemberOf($actor, $reception->tenant_organization_id, $reception->receiving_organization_id);
    }

    /** R3/R4: registrar la conciliación de una sola parte; solo la transportadora. */
    public function registerSingleParty(User $actor, UnloadReceptionGroup $group): bool
    {
        $reception = $group->reception;

        if ($reception === null || ! self::canManage($actor) || ! self::isSingleParty($reception)) {
            return false;
        }

        return $actor->tenant_organization_id === $reception->tenant_organization_id;
    }

    /**
     * R4 (revisión de código, hallazgo 5): definición ÚNICA, del lado SQL, de
     * quién ve una conciliación o un grupo por conciliar. Sin
     * `conciliations.read` o sin organización, nada; el staff con el permiso,
     * todo; los demás, lo que `$parties` restrinja a su organización (que
     * arma {@see self::partiesClause()} con las columnas de cada tabla). La
     * usan `Conciliation::scopeVisibleTo()` y
     * `UnloadReceptionGroup::scopeVisibleTo()`.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  Closure(Builder, int): void  $parties
     */
    public static function applyVisibility(Builder $query, User $actor, Closure $parties): void
    {
        if (! $actor->hasPermission(self::READ_PERMISSION)) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($actor->isPlatformStaff()) {
            return;
        }

        if ($actor->tenant_organization_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $parties($query, $actor->tenant_organization_id);
    }

    /**
     * R3/R4 (H2): la organización es la transportadora, o la receptora de una
     * recepción PLATFORM. `$platformOnly` restringe a PLATFORM según dónde
     * esté la recepción respecto de `$query`.
     *
     * @param  Closure(Builder): void  $platformOnly
     */
    public static function partiesClause(Builder $query, int $organizationId, string $carrierColumn, string $receiverColumn, Closure $platformOnly): void
    {
        $query->where(fn (Builder $parties) => $parties
            ->where($carrierColumn, $organizationId)
            ->orWhere(function (Builder $receiver) use ($receiverColumn, $organizationId, $platformOnly) {
                $receiver->where($receiverColumn, $organizationId);
                $platformOnly($receiver);
            }));
    }

    /** R3: modo que tendría la conciliación de un grupo de esta recepción (se fija al abrir). */
    public static function modeFor(UnloadReception $reception): string
    {
        return self::isSingleParty($reception) ? Conciliation::MODE_SINGLE_PARTY : Conciliation::MODE_BILATERAL;
    }

    private static function isSingleParty(UnloadReception $reception): bool
    {
        return ! $reception->isPlatform()
            || $reception->tenant_organization_id === $reception->receiving_organization_id;
    }

    /**
     * R4: `conciliations.manage`, no staff, organización activa y (revisión de
     * código, hallazgo 1) uno de los roles de la transición OPEN -> AGREED del
     * workflow de sistema: quien no puede acordar no abre, no contrapropone
     * ni registra una sola parte, y los `permissions` salen en false.
     */
    private static function canManage(User $actor): bool
    {
        return $actor->hasPermission(self::MANAGE_PERMISSION)
            && ! $actor->isPlatformStaff()
            && $actor->tenantOrganization?->is_active === true
            && ConciliationWorkflowService::actorMayAgree($actor);
    }

    private static function isMemberOf(User $actor, ?int ...$organizationIds): bool
    {
        return $actor->tenant_organization_id !== null
            && in_array($actor->tenant_organization_id, $organizationIds, true);
    }
}
