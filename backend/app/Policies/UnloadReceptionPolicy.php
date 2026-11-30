<?php

namespace App\Policies;

use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\User;

/**
 * Spec 015 (US1, T011, research R4 y R9, contracts §1): quién opera la
 * recepción de un punto de descargue.
 *
 *   - Transportador: la tripulación asignada (Conductor/Auxiliar con
 *     `transport_routes.execute`, alcance de la 014) o Logística de la
 *     organización del recorrido -- exactamente `CollectionRoutePolicy::execute()`.
 *   - Planta (`viewAsPlant`, `weigh`, `signAsReceiver`; US2, contracts §2):
 *     usuario con `unload_receptions.weigh` de la organización receptora, que
 *     accede por la Solicitud de Descargue de su planta
 *     (`UnloadRequest::isAccessibleBy`), solo en PLATFORM. No ve la recepción
 *     mientras está OPEN (no hay nada que pesar). El staff no pesa ni firma.
 *
 * Las reglas de estado (OPEN para declarar, DECLARED para pesar) las aplica
 * el servicio con un 422; aquí solo quién. `permissionsFor()` sí las combina.
 */
class UnloadReceptionPolicy
{
    public function __construct(private readonly CollectionRoutePolicy $routes) {}

    /** Abrir o ver la recepción de un punto del recorrido (contracts §1). */
    public function openOnRoute(User $actor, TransportRoute $route): bool
    {
        return $this->routes->execute($actor, $route);
    }

    public function execute(User $actor, UnloadReception $reception): bool
    {
        $route = $reception->relationLoaded('route') ? $reception->route : $reception->route()->first();

        return $route !== null && $this->routes->execute($actor, $route);
    }

    public function declareUnload(User $actor, UnloadReception $reception): bool
    {
        return $this->execute($actor, $reception);
    }

    /** Spec 029 (Clarification 13): leer el lado de la planta. */
    public const PLANT_READ_PERMISSIONS = ['unload_receptions.read', 'unload_receptions.weigh'];

    /**
     * Contracts §2: la planta (`unload_receptions.weigh` de la receptora, por
     * su Solicitud de Descargue). Solo en PLATFORM; nunca el staff. Spec 029
     * (Clarification 13): `$forReading` acepta también `unload_receptions.read`.
     */
    public function plantSide(User $actor, UnloadReception $reception, bool $forReading = false): bool
    {
        if ($actor->isPlatformStaff() || ! $reception->isPlatform() || ! ($forReading ? self::mayReadPlantSide($actor) : $actor->hasPermission('unload_receptions.weigh'))
            || $actor->tenant_organization_id === null
            || (int) $actor->tenant_organization_id !== (int) $reception->receiving_organization_id) {
            return false;
        }

        $request = $reception->relationLoaded('unloadRequest') ? $reception->unloadRequest : $reception->unloadRequest()->first();

        return $request !== null && $request->isAccessibleBy($actor);
    }

    /** Contracts §2 (detalle de la planta): además, la recepción ya se declaró. Spec 029: `read` o `weigh`. */
    public function viewAsPlant(User $actor, UnloadReception $reception): bool
    {
        return $reception->status !== UnloadReception::STATUS_OPEN && $this->plantSide($actor, $reception, forReading: true);
    }

    /** Spec 029 (Clarification 13): `unload_receptions.read` o `unload_receptions.weigh`. */
    public static function mayReadPlantSide(User $actor): bool
    {
        foreach (self::PLANT_READ_PERMISSIONS as $permission) {
            if ($actor->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /** FR-005: en PLATFORM pesa la planta; el transportador no (salvo que sea la misma organización receptora). */
    public function weigh(User $actor, UnloadReception $reception): bool
    {
        return $this->plantSide($actor, $reception);
    }

    /**
     * Spec 015 (US3, T025, R7): `FileController` autoriza el comprobante
     * (`UNLOAD_RECEPTION` / `UNLOAD_RECEIPT`) contra esta policy. Ver y
     * descargar: quien ve la recepción -- la tripulación asignada o Logística
     * (`execute`), quien ve el recorrido (`CollectionRoutePolicy::view`) o la
     * planta (`viewAsPlant`, solo PLATFORM). Otra organización, no. Spec 016
     * (T020, M1; aclaración 23): quien salió del recorrido, solo la que
     * declaró o la del descargue que cerró.
     */
    public function view(User $actor, UnloadReception $reception): bool
    {
        if ($this->execute($actor, $reception) || $this->viewAsPlant($actor, $reception)) {
            return true;
        }

        $route = $reception->relationLoaded('route') ? $reception->route : $reception->route()->first();

        if ($route === null) {
            return false;
        }

        // Spec 016 (T020, M1, aclaraciones 20 y 23): quien salió del
        // recorrido solo ve la recepción en la que participó -- la que
        // declaró (`unload_receptions.declared_by`) o la del descargue que
        // cerró (`executed_by` de la parada: firmó el MDE como transportador
        // o cerró en externo) --, aunque la haya terminado la tripulación nueva.
        return $this->routes->view($actor, $route)
            || ($this->routes->viewAsPastCrew($actor, $route) && $this->participatedIn($actor, $reception));
    }

    /** Spec 016 (aclaración 23): el actor declaró la recepción o cerró su descargue. */
    private function participatedIn(User $actor, UnloadReception $reception): bool
    {
        return (int) $reception->declared_by === (int) $actor->id
            || TransportRouteStop::query()->whereKey($reception->transport_route_stop_id)->where('executed_by', $actor->id)->exists();
    }

    /** R7: subir (o quitar) un comprobante = `uploadReceipt()`. */
    public function update(User $actor, UnloadReception $reception): bool
    {
        return $this->uploadReceipt($actor, $reception);
    }

    /** R7: el comprobante lo sube el transportador en EXTERNAL, mientras no esté cerrada. */
    public function uploadReceipt(User $actor, UnloadReception $reception): bool
    {
        return ! $reception->isPlatform() && ! $reception->isClosed() && $this->execute($actor, $reception);
    }

    /**
     * Contracts §1 `external-close`: quién -- la tripulación o Logística, solo
     * en EXTERNAL. El estado (DECLARED) y el comprobante los exige el
     * servicio con 422 (T029, hallazgo T4: el controlador autoriza con esta
     * policy y el servicio vuelve a verificar el modo).
     */
    public function closeExternal(User $actor, UnloadReception $reception): bool
    {
        return ! $reception->isPlatform() && $this->execute($actor, $reception);
    }

    /** @return array{can_declare: bool, can_weigh: bool, can_upload_receipt: bool, can_close: bool} */
    public function permissionsFor(User $actor, UnloadReception $reception): array
    {
        return [
            'can_declare' => $reception->status === UnloadReception::STATUS_OPEN && $this->declareUnload($actor, $reception),
            'can_weigh' => $reception->status === UnloadReception::STATUS_DECLARED && $this->weigh($actor, $reception),
            'can_upload_receipt' => $this->uploadReceipt($actor, $reception),
            'can_close' => $reception->status === UnloadReception::STATUS_DECLARED && $this->closeExternal($actor, $reception),
        ];
    }
}
