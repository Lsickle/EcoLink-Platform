<?php

namespace App\Services;

use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14) -- mecánica
 * de transición de `transport_schedules.transport_status_id` vía el motor de
 * Workflow genérico (`entity_type=SCHEDULING`, `TransportScheduleWorkflowSeeder`).
 * Mismo patrón EXACTO que `ServiceRequestApprovalService::transitionHeader()`:
 * resuelve `Workflow::resolveFor('SCHEDULING', $schedule->organization_id)`,
 * valida que exista una `workflow_transition` real desde el código actual
 * hacia el destino, autoriza al actor contra `workflow_transition_roles`, y
 * deja rastro en `workflow_logs` (`process_type=TRANSPORT_SCHEDULE`).
 *
 * A diferencia de Solicitudes de Servicio, aquí NO hay agregado
 * cabecera<->ítems (D-S01/D-S27) -- `transport_schedules` no depende del
 * estado de sus `transport_schedule_items` para transicionar, así que esta
 * clase solo necesita el método de transición de UNA fila, sin
 * `recalculateHeaderStatus()` equivalente.
 */
class TransportScheduleWorkflowService
{
    /**
     * Spec 016 (aclaración 11; T020, revisión de seguridad B1, y revisión de
     * código): aristas hacia atrás `[from, to]` que solo aplica el traspaso
     * de recolecciones (`CollectionRouteStopTransfer`). Se identifican por
     * código de estado y no por `is_automatic`: una organización puede marcar
     * `is_automatic` en cualquier arista de su workflow clonado, y eso no
     * debe romper confirmar, salir ni "Recogido".
     *
     * @var list<array{0: string, 1: string}>
     */
    public const TRANSFER_ONLY_TRANSITIONS = [['CONF', 'BOR'], ['EJEC', 'BOR'], ['EJEC', 'CONF']];

    /**
     * Público y reutilizado por `TransportScheduleController::submit()`/
     * `confirm()`/`cancel()` -- evita duplicar la resolución del motor de
     * Workflow en el controller.
     *
     * Spec 016 (B1): las aristas de `TRANSFER_ONLY_TRANSITIONS` solo las
     * aplica quien las pide como automáticas (`$automatic = true`, hoy solo
     * el traspaso); al resto se le responde 422, aunque el workflow no las
     * marque `is_automatic`. Las demás aristas no cambian de comportamiento.
     */
    public static function transition(TransportSchedule $schedule, User $actor, string $toCode, bool $authorizeActor = true, bool $automatic = false): TransportSchedule
    {
        $schedule->loadMissing('transportStatus');
        $fromCode = $schedule->transportStatus?->code;

        if ($fromCode === $toCode) {
            return $schedule;
        }

        $transition = self::findTransition($schedule, $toCode);

        if ($transition === null) {
            throw ValidationException::withMessages([
                'transport_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para esta programación."],
            ]);
        }

        if (! $automatic && in_array([$fromCode, $toCode], self::TRANSFER_ONLY_TRANSITIONS, true)) {
            throw ValidationException::withMessages([
                'transport_status' => ["La transición de {$fromCode} a {$toCode} es automática: solo la aplica el sistema al traspasar la recolección a otro recorrido."],
            ]);
        }

        // Spec 012 (edge case "solicitud cancelada por el Generador"): un
        // efecto automático de otra acción ya autorizada no exige el rol del
        // workflow al actor (`$authorizeActor = false`).
        if ($authorizeActor) {
            self::assertActorAuthorizedForTransition($actor, $transition);
        }

        $status = TransportStatus::query()->where('code', $toCode)->first();

        if ($status === null) {
            throw new \LogicException("Catálogo transport_statuses sin el valor '{$toCode}' sembrado.");
        }

        return DB::transaction(function () use ($schedule, $actor, $fromCode, $toCode, $status) {
            $schedule->forceFill(['transport_status_id' => $status->id, 'updated_by' => $actor->id])->save();

            // Hallazgo Medio (revisión de seguridad Programación/Dispatch,
            // 2026-07-19): apaga `transport_schedule_items.is_active` para
            // liberar el ítem y mantener el índice único parcial
            // `transport_schedule_items_active_unique` en sincronía.
            //
            // Spec 012 (research R6, data-model.md): SOLO en `CANC`
            // (cancelada, quitada de un recorrido Confirmado, No recogido). En
            // `FIN` (Recogido) los ítems siguen activos: el residuo ya
            // recogido no vuelve a pendientes. Ninguna pantalla vieja llega a
            // `FIN`, así que no cambia comportamiento observable allí.
            if ($toCode === 'CANC') {
                $schedule->items()->update(['is_active' => false]);

                // Spec 013 (FR-012, RN-MAN-022, RN-196, research R2.6): cancelar
                // una recolección con manifiesto lo anula y lo conserva.
                ManifestLoadIssuer::voidActiveForSchedule($schedule, $actor, ManifestLoadIssuer::CANCELLED_REASON);
            }

            self::logWorkflowTransition($schedule, $actor, $fromCode, $toCode);

            return $schedule->fresh();
        });
    }

    /**
     * Transición configurada en el workflow vigente desde el estado actual
     * de la programación hacia `$toCode`, o null. Spec 016 (T020, B1): el
     * traspaso la consulta antes para responder un 422 claro si el workflow
     * de la organización (p. ej. un clon) no tiene la arista.
     */
    public static function findTransition(TransportSchedule $schedule, string $toCode): ?WorkflowTransition
    {
        $schedule->loadMissing('transportStatus');

        return self::resolveWorkflow($schedule->organization_id)?->currentVersion
            ?->transitions()
            ->where('from_status_code', $schedule->transportStatus?->code)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();
    }

    /**
     * Spec 012: `TRANSPORT_ROUTE` (recorrido) comparte `entity_type =
     * SCHEDULING`. Una personalización de la organización (clon, sin
     * `workflow_entity_bindings`) se sigue respetando; el BASE se
     * desambigua por la tabla `transport_schedules` (mismo mecanismo que
     * `MANIFEST_LOAD`/`MANIFEST_UNLOAD`).
     */
    private static function resolveWorkflow(?int $organizationId): ?Workflow
    {
        $workflow = Workflow::resolveFor('SCHEDULING', $organizationId);

        if ($workflow !== null && $workflow->tenant_organization_id !== null) {
            return $workflow;
        }

        return Workflow::resolveFor('SCHEDULING', null, 'transport_schedules');
    }

    /**
     * Mismo criterio que `ServiceRequestApprovalService::logWorkflowTransition()`:
     * `tenant_organization_id` = organización DUEÑA de la programación
     * (`$schedule->organization_id`), nunca el tenant del actor -- evita que,
     * cuando actúa platform staff, el log quede atribuido al tenant
     * PLATAFORMA en vez de a la organización real dueña del proceso.
     */
    private static function logWorkflowTransition(TransportSchedule $schedule, User $actor, ?string $fromCode, string $toCode): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $schedule->organization_id,
            'user_id' => $actor->id,
            'process_type' => 'TRANSPORT_SCHEDULE',
            'process_id' => $schedule->id,
            'event_code' => "TRANSPORT_SCHEDULE_{$toCode}",
            'event_name' => "Programación de transporte transicionada a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} de la programación '{$schedule->schedule_number}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * Mismo criterio exacto que
     * `ServiceRequestApprovalService::assertActorAuthorizedForTransition()`.
     */
    private static function assertActorAuthorizedForTransition(User $actor, WorkflowTransition $transition): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $transitionRoles = $transition->roles;

        if ($transitionRoles->isEmpty()) {
            return;
        }

        foreach ($transitionRoles as $transitionRole) {
            if ($transitionRole->role_id !== null && $transitionRole->role !== null && $actor->hasRole($transitionRole->role->code)) {
                return;
            }

            if ($transitionRole->business_role_id !== null
                && $actor->tenantOrganization?->businessRoles()
                    ->where('business_roles.id', $transitionRole->business_role_id)
                    ->wherePivot('is_active', true)
                    ->exists()) {
                return;
            }
        }

        abort(403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');
    }
}
