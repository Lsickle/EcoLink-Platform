<?php

namespace App\Policies;

use App\Models\UnloadRequest;
use App\Models\User;

/**
 * Fase 4 "Cita de Recepción en Planta" -- `unload_requests`. Acceso DUAL NO
 * simétrico (mismo criterio que `ManifestLoadPolicy`): AMBOS lados
 * (`carrier_organization_id` -- quien transporta -- y la organización
 * RECEPTORA dueña de `receiving_branch_id`) pueden VER la solicitud, pero
 * solo el lado TRANSPORTADOR puede crearla/enviarla, y solo el lado
 * RECEPTOR puede decidir (Aprobar/Rechazar) -- ver punto 5 del enunciado de
 * esta tarea ("la planta que RECIBE... decide; quien coordina/transporta
 * puede leer + contraproponer/confirmar franjas, no decidir la aprobación").
 */
class UnloadRequestPolicy
{
    /** Ver la solicitud; también lo guardan sus avisos de la bandeja (spec 022, T022 H2b). */
    public const READ_PERMISSION = 'unload_requests.read';

    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('unload_requests.read');
    }

    public function view(User $actor, UnloadRequest $unloadRequest): bool
    {
        return $actor->hasPermission(self::READ_PERMISSION) && $unloadRequest->isAccessibleBy($actor);
    }

    /**
     * Creación manual (D-RCP, caso "anticipada") -- solo el lado
     * TRANSPORTADOR (carrier, o el propio Generador en autotransporte)
     * puede iniciar una solicitud, mismo criterio que
     * `TransportSchedulePolicy::create()`.
     */
    public function create(User $actor): bool
    {
        return $actor->hasPermission('unload_requests.create');
    }

    /**
     * Cubre `submit()`, `update()` y `destroy()` (spec 009, FR-018) -- solo
     * el lado TRANSPORTADOR (dueño de `carrier_organization_id`) puede
     * enviar, editar o eliminar su propia solicitud.
     */
    public function manage(User $actor, UnloadRequest $unloadRequest): bool
    {
        return $actor->hasPermission('unload_requests.update')
            && ($actor->isPlatformStaff() || ($unloadRequest->carrier_organization_id !== null && $unloadRequest->carrier_organization_id === $actor->tenant_organization_id));
    }

    /**
     * Cubre `approve()`/`reject()` -- decide la organización del PASO ACTUAL
     * (spec 009, data-model.md, `UnloadRequest::pendingDeciderOrganizationId()`):
     *   - en un paso (solicitudes automáticas, o destinatario dueño de la
     *     sede): la organización RECEPTORA, como hasta ahora (FR-019, FR-026);
     *   - en dos pasos (US3): primero el destinatario (Subgestor) y después la
     *     receptora (Gestor) (FR-020).
     *
     * En un estado sin decisión pendiente (Borrador, Aprobada, Rechazada) se
     * conserva la receptora, para que el controlador siga respondiendo 422
     * "estado incorrecto" en vez de 403.
     */
    public function decide(User $actor, UnloadRequest $unloadRequest): bool
    {
        if (! $actor->hasPermission('unload_requests.decide')) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        $deciderOrganizationId = $unloadRequest->pendingDeciderOrganizationId() ?? $unloadRequest->receivingOrganizationId();

        return $deciderOrganizationId !== null && $deciderOrganizationId === $actor->tenant_organization_id;
    }
}
