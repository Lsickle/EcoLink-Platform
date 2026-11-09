<?php

namespace App\Services;

use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012 (FR-019, data-model.md): transición de
 * `transport_routes.transport_status_id` de un recorrido de recolección por
 * el motor de Workflow (`TRANSPORT_ROUTE`, `TransportRouteWorkflowSeeder`).
 * Mismo patrón que `TransportScheduleWorkflowService`, sobre la fila YA
 * bloqueada por el llamador (`CollectionRouteEditor::lockAndCheckVersion()`).
 *
 * Comparte `entity_type = SCHEDULING` con `TRANSPORT_SCHEDULE`; se resuelve
 * por la tabla `transport_routes`. Sin personalización por organización
 * todavía (un clon no copia `workflow_entity_bindings`, ver
 * `WorkflowController::CLONE_UNSUPPORTED_ENTITY_TYPES`).
 */
class TransportRouteWorkflowService
{
    public static function transition(TransportRoute $route, User $actor, string $toCode, array $attributes = []): TransportRoute
    {
        $fromCode = $route->statusCode();

        $transition = Workflow::resolveFor('SCHEDULING', null, 'transport_routes')
            ?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();

        if ($transition === null) {
            throw ValidationException::withMessages([
                'status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para este recorrido."],
            ]);
        }

        self::assertActorAuthorized($actor, $transition);

        $statusId = TransportStatus::query()->where('code', $toCode)->value('id')
            ?? throw new \LogicException("Catálogo transport_statuses sin el valor '{$toCode}' sembrado.");

        $route->forceFill([...$attributes, 'transport_status_id' => $statusId, 'updated_by' => $actor->id])->save();
        $route->unsetRelation('transportStatus');

        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $route->organization_id,
            'user_id' => $actor->id,
            'process_type' => 'TRANSPORT_ROUTE',
            'process_id' => $route->id,
            'event_code' => "TRANSPORT_ROUTE_{$toCode}",
            'event_name' => "Recorrido transicionado a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} del recorrido '{$route->route_code}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);

        return $route;
    }

    /** Mismo criterio que `TransportScheduleWorkflowService::assertActorAuthorizedForTransition()`. */
    private static function assertActorAuthorized(User $actor, WorkflowTransition $transition): void
    {
        if ($actor->isPlatformStaff() || $transition->roles->isEmpty()) {
            return;
        }

        foreach ($transition->roles as $transitionRole) {
            if ($transitionRole->role !== null && $actor->hasRole($transitionRole->role->code)) {
                return;
            }
        }

        abort(403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');
    }
}
