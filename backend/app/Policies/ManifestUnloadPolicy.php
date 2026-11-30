<?php

namespace App\Policies;

use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Services\ManifestUnloadSignatureService;

/**
 * Módulo Manifiesto de Descargue, Fase 5. Acceso dual NO simétrico (punto 6
 * del enunciado de esta tarea, mismo criterio que `ManifestLoadPolicy` con
 * los lados invertidos): la organización RECEPTORA
 * (`receiving_organization_id`, dueña de la planta donde se descarga)
 * gestiona/inspecciona/genera/cancela; el lado transportador (derivado de la
 * `unload_request` asociada, `carrier_organization_id` -- cubre autotransporte,
 * D-PRG-04) solo puede leer + firmar como `driver_signer_person_id`.
 *
 * Spec 015 (US2, T022, contracts §2): el MDE de un recorrido
 * (`transport_route_stop_id`) se ve con `viewRouteManifest()` -- receptora
 * (`manifest_unloads.read`, `unload_receptions.weigh` o, spec 029,
 * `unload_receptions.read`), transportador
 * (`CollectionRoutePolicy::view`: Logística de su organización o la
 * tripulación asignada en su ventana de la 014) y el staff -- y se firma con
 * `recordSignature()`. Spec 016 (T020, M1, aclaración 20): quien salió del
 * recorrido ve solo el MDE con su firma CARRIER. El flujo de la Fase 5 no cambia.
 */
class ManifestUnloadPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('manifest_unloads.read');
    }

    public function view(User $actor, ManifestUnload $manifestUnload): bool
    {
        if ($manifestUnload->transport_route_stop_id !== null) {
            return $this->viewRouteManifest($actor, $manifestUnload);
        }

        return $actor->hasPermission('manifest_unloads.read') && $manifestUnload->isAccessibleBy($actor);
    }

    /** Spec 015 (contracts §2 "GET manifest-unloads"): ver el docblock de la clase. */
    public function viewRouteManifest(User $actor, ManifestUnload $manifestUnload): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        if ($actor->tenant_organization_id !== null
            && (int) $actor->tenant_organization_id === (int) $manifestUnload->receiving_organization_id
            // Spec 029 (code-review 6): también quien lee la recepción de la planta (Dirección de planta).
            && ($actor->hasPermission('manifest_unloads.read') || $actor->hasPermission('unload_receptions.weigh') || $actor->hasPermission('unload_receptions.read'))) {
            return true;
        }

        $route = ManifestUnloadSignatureService::routeOf($manifestUnload);

        if ($route === null || (int) $route->organization_id !== (int) $actor->tenant_organization_id) {
            return false;
        }

        $routes = new CollectionRoutePolicy;

        // Spec 016 (T020, M1, aclaración 20): quien salió del recorrido ve
        // solo el MDE que firmó como transportador (firma CARRIER de la
        // persona de su ficha).
        return $routes->view($actor, $route)
            || ($routes->viewAsPastCrew($actor, $route) && self::signedAsCarrier($actor, $manifestUnload));
    }

    /** Spec 016 (T020, M1): hay una firma CARRIER de la persona de la ficha del actor. */
    private static function signedAsCarrier(User $actor, ManifestUnload $manifestUnload): bool
    {
        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);

        return $personnel !== null
            && ManifestUnloadSignature::query()
                ->where('manifest_unload_id', $manifestUnload->id)
                ->where('signer_role', ManifestUnloadSignature::ROLE_CARRIER)
                ->where('person_id', $personnel->person_id)
                ->exists();
    }

    /**
     * Spec 015 (T022, aclaración 6): firma en sitio del MDE de un recorrido.
     *   - RECEIVER: la planta (`UnloadReceptionPolicy::plantSide()`).
     *   - CARRIER: el Conductor/Auxiliar asignado (`transport_routes.execute`
     *     + `CollectionRoutePolicy::isAssignedTo()`); Logística no firma en
     *     sitio.
     * El staff nunca firma.
     */
    public function recordSignature(User $actor, ManifestUnload $manifestUnload, string $role): bool
    {
        if ($actor->isPlatformStaff() || $manifestUnload->transport_route_stop_id === null) {
            return false;
        }

        if ($role === ManifestUnloadSignature::ROLE_RECEIVER) {
            $reception = UnloadReception::query()->where('manifest_unload_id', $manifestUnload->id)->first();

            return $reception !== null && app(UnloadReceptionPolicy::class)->plantSide($actor, $reception);
        }

        $route = ManifestUnloadSignatureService::routeOf($manifestUnload);

        return $role === ManifestUnloadSignature::ROLE_CARRIER
            && $route !== null
            && $actor->hasPermission('transport_routes.execute')
            && CollectionRoutePolicy::isAssignedTo($actor, $route);
    }

    /**
     * Solo la organización RECEPTORA dueña de `$unloadRequest.receiving_branch_id`
     * puede crear el manifiesto de descargue derivado de esa solicitud -- o
     * platform staff.
     */
    public function create(User $actor, UnloadRequest $unloadRequest): bool
    {
        if (! $actor->hasPermission('manifest_unloads.create')) {
            return false;
        }

        return $actor->isPlatformStaff() || $unloadRequest->receivingOrganizationId() === $actor->tenant_organization_id;
    }

    /**
     * Cubre `inspectItems()`/`generate()`/`complete()` -- SOLO el lado
     * RECEPTOR (dueño del manifiesto) puede disparar estas acciones/
     * transiciones humanas, nunca el lado transportador (que solo lee/firma).
     * No alcanzable en un estado FINAL (`Closed`/`Cancelled`).
     */
    public function manage(User $actor, ManifestUnload $manifestUnload): bool
    {
        // Spec 015 (T029, hallazgo T1): el MDE de un recorrido no se gestiona
        // con el flujo de la Fase 5 (se genera al pesar y se cierra con las
        // firmas); antes podía quedar CANCELLED y la recepción atascada.
        if ($manifestUnload->transport_route_stop_id !== null) {
            return false;
        }

        return $actor->hasPermission('manifest_unloads.update')
            && ($actor->isPlatformStaff() || $manifestUnload->receiving_organization_id === $actor->tenant_organization_id)
            && ! $manifestUnload->manifestStatus?->is_final;
    }

    /**
     * Hallazgo Media (especialista-seguridad, 2026-07-20): `FileController`
     * autoriza SIEMPRE vía `Gate::authorize('update', $entity)` para
     * subir/borrar evidencias (ver su docblock -- "delega en SU Policy
     * real"), pero esta Policy nunca expuso un método `update()` -- solo
     * `manage()`. Como Laravel resuelve una habilidad ausente como "denegado"
     * (nunca lanza), `Gate::authorize('update', ...)` resolvía `false` para
     * CUALQUIER actor, incluido el receptor legítimo -- la subida de
     * evidencias fallaba CERRADO para todos, no era una fuga, pero
     * contradecía el docblock de `File.php`. Delega en la MISMA lógica que
     * `manage()` (mismo criterio de autorización: solo el receptor gestiona,
     * nunca en un estado FINAL) -- no se duplica la regla, se alias.
     */
    public function update(User $actor, ManifestUnload $manifestUnload): bool
    {
        return $this->manage($actor, $manifestUnload);
    }

    public function cancel(User $actor, ManifestUnload $manifestUnload): bool
    {
        // Spec 015 (T029, T1; aclaración 15): la cancelación del flujo viejo
        // no aplica al MDE de un recorrido; se corrige con `reweigh`.
        if ($manifestUnload->transport_route_stop_id !== null) {
            return false;
        }

        return $actor->hasPermission('manifest_unloads.cancel')
            && ($actor->isPlatformStaff() || $manifestUnload->receiving_organization_id === $actor->tenant_organization_id)
            && ! $manifestUnload->manifestStatus?->is_final;
    }

    /**
     * Autorización GRUESA (permiso + acceso al recurso, ambos lados) -- el
     * anti-IDOR FINO de "solo la organización correspondiente al tipo de
     * firmante" vive en `ManifestUnloadSignatureService::assertActorCanSign()`.
     */
    public function sign(User $actor, ManifestUnload $manifestUnload): bool
    {
        return $actor->hasPermission('manifest_unloads.sign') && $manifestUnload->isAccessibleBy($actor);
    }
}
