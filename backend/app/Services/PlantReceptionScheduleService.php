<?php

namespace App\Services;

use App\Models\ManifestUnload;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\WorkflowLog;
use App\Notifications\ReceptionScheduleNotification;
use App\Policies\PlantReceptionSchedulePolicy;
use App\Services\Notifications\InboxNotifier;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cita de recepción en planta -- capa de servicio propia (D-PRG-02), NO el
 * motor de Workflow genérico (`status` es VARCHAR libre).
 *
 * Spec 010 (decisión 1): la programa SOLO la planta receptora. Estados
 * (FR-001, data-model.md):
 *   DRAFT --mover--> DRAFT --notificar--> SCHEDULED --mover--> SCHEDULED (cambios sin notificar)
 *   DRAFT --quitar--> borrado lógico
 *   SCHEDULED --cancelar y notificar--> CANCELLED (decisión 13)
 * El flujo bilateral (propuesta, contrapropuesta, confirmación y
 * reprogramación con versiones) se retiró.
 *
 * Todas las escrituras: `lockForUpdate` + relectura + 409 si la cita cambió
 * (FR-020), re-evaluación de la Policy sobre la fila bloqueada y un
 * `WorkflowLog` con `process_type=PLANT_RECEPTION_SCHEDULE` (FR-023).
 *
 * Métodos ESTÁTICOS -- mismo criterio que el resto de `App\Services` sin
 * estado de instancia.
 */
class PlantReceptionScheduleService
{
    /**
     * Crea la cita en Borrador (FR-009) sobre una solicitud Aprobada
     * (RN-RCP-015). Como máximo UNA cita vigente por solicitud (índice único
     * parcial `plant_reception_schedules_active_unique`).
     *
     * @param  array{scheduled_date: string, scheduled_start_at: string, scheduled_end_at: string}  $slot
     */
    public static function create(UnloadRequest $unloadRequest, User $actor, array $slot): PlantReceptionSchedule
    {
        self::assertUnloadRequestApproved($unloadRequest);

        return DB::transaction(function () use ($unloadRequest, $actor, $slot) {
            // Dos creaciones simultáneas no deben pasar las dos el chequeo de
            // "no hay cita vigente".
            $lockedRequest = UnloadRequest::query()->whereKey($unloadRequest->id)->lockForUpdate()->firstOrFail();
            self::assertUnloadRequestApproved($lockedRequest);
            abort_unless((new PlantReceptionSchedulePolicy)->proposeOn($actor, $lockedRequest), 403, 'No tiene acceso a esta solicitud de descargue.');
            abort_if($lockedRequest->activeReceptionSchedule()->exists(), 409, 'Esta solicitud ya tiene una cita de recepción vigente. Recargue el calendario.');

            // `status` y las columnas de servidor no están en $fillable: se
            // construye con `fill()` + `forceFill()` para que queden también
            // en memoria. `proposed_by_*` es NOT NULL desde la Fase 4: se
            // llena con la planta y el actor (spec 010, data-model.md).
            $schedule = new PlantReceptionSchedule;
            $schedule->fill([
                'tenant_organization_id' => $lockedRequest->tenant_organization_id,
                'unload_request_id' => $lockedRequest->id,
                'receiving_branch_id' => $lockedRequest->receiving_branch_id,
                'scheduled_date' => $slot['scheduled_date'],
                'scheduled_start_at' => self::utc($slot['scheduled_start_at']),
                'scheduled_end_at' => self::utc($slot['scheduled_end_at']),
                'proposed_by_role' => PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR,
                'proposed_by_user_id' => $actor->id,
                'proposed_at' => now(),
                'is_active' => true,
            ]);
            $schedule->forceFill([
                'status' => PlantReceptionSchedule::STATUS_DRAFT,
                'has_unnotified_changes' => false,
                'version_number' => 1,
                'parent_schedule_id' => null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $schedule->save();

            self::log($schedule, $actor, 'CREATED', null, "Cita de recepción creada en Borrador para la solicitud '{$lockedRequest->request_number}'.", [
                'to' => self::slotOf($schedule),
            ]);

            return $schedule;
        });
    }

    /**
     * Mueve o redimensiona la cita en la MISMA fila (research R2). Si ya
     * estaba Programada, queda con cambios sin notificar (FR-005). El horario
     * anterior queda en el `WorkflowLog` (FR-004).
     *
     * @param  array{scheduled_date: string, scheduled_start_at: string, scheduled_end_at: string}  $slot
     */
    public static function move(PlantReceptionSchedule $schedule, User $actor, array $slot, ?string $expectedUpdatedAt = null): PlantReceptionSchedule
    {
        self::assertVigente($schedule, 'Solo se puede mover una cita en Borrador o Programada.');

        return DB::transaction(function () use ($schedule, $actor, $slot, $expectedUpdatedAt) {
            // T033c (B2): primero la solicitud, luego la cita (mismo orden que create() y el manifiesto).
            self::lockUnloadRequestStillOpen($schedule);
            $locked = self::lockUnchanged($schedule, $actor, $expectedUpdatedAt);
            $from = self::slotOf($locked);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'scheduled_date' => $slot['scheduled_date'],
                'scheduled_start_at' => self::utc($slot['scheduled_start_at']),
                'scheduled_end_at' => self::utc($slot['scheduled_end_at']),
                'updated_by' => $actor->id,
            ]);

            // Code-review 6: la marca compara con lo NOTIFICADO; si la cita
            // vuelve al horario que conoce el Generador, queda en false.
            if ($locked->status === PlantReceptionSchedule::STATUS_SCHEDULED) {
                $locked->forceFill(['has_unnotified_changes' => ! self::sameSlot(
                    $locked->scheduled_start_at, $locked->scheduled_end_at,
                    $locked->last_notified_start_at, $locked->last_notified_end_at,
                )]);
            }

            $locked->save();

            self::log($locked, $actor, 'MOVED', $previousStatus, 'Horario de la cita de recepción cambiado.', [
                'from' => $from,
                'to' => self::slotOf($locked),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Quita un Borrador: borrado lógico, `is_active=false`; la solicitud
     * vuelve al panel de pendientes (spec 010 edge case).
     */
    public static function removeDraft(PlantReceptionSchedule $schedule, User $actor, ?string $expectedUpdatedAt = null): void
    {
        if ($schedule->status !== PlantReceptionSchedule::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede quitar sin notificar una cita en Borrador.'],
            ]);
        }

        DB::transaction(function () use ($schedule, $actor, $expectedUpdatedAt) {
            $locked = self::lockUnchanged($schedule, $actor, $expectedUpdatedAt);

            $locked->forceFill(['is_active' => false, 'updated_by' => $actor->id])->save();
            $locked->delete();

            self::log($locked, $actor, 'REMOVED', PlantReceptionSchedule::STATUS_DRAFT, 'Borrador de la cita de recepción quitado.', [
                'from' => self::slotOf($locked),
            ]);
        });
    }

    /**
     * "Notificar agendamiento" (FR-014, decisiones 7 y 8): DRAFT -> SCHEDULED,
     * o limpia la marca de cambios sin notificar. Registra el envío y sus
     * destinatarios (R3) y encola un correo por destinatario.
     *
     * `kind` (data-model.md): CHANGED si el horario difiere del último
     * notificado (y lo guarda como "anterior"); si no, SCHEDULED (primer envío
     * o reenvío, US2 escenario 6).
     *
     * Sin destinatarios con correo: 422 y la cita no cambia (FR-016).
     */
    public static function notify(PlantReceptionSchedule $schedule, User $actor, ?string $expectedUpdatedAt = null): PlantReceptionScheduleNotification
    {
        self::assertVigente($schedule, 'Solo se puede notificar una cita en Borrador o Programada.');

        $notification = DB::transaction(function () use ($schedule, $actor, $expectedUpdatedAt) {
            // T033c (B2): primero la solicitud, luego la cita (mismo orden que create() y el manifiesto).
            $unloadRequest = self::lockUnloadRequestStillOpen($schedule);
            $locked = self::lockUnchanged($schedule, $actor, $expectedUpdatedAt);
            $recipients = self::recipientsOrFail($unloadRequest);
            $previousStatus = $locked->status;

            $changed = $locked->last_notified_start_at !== null
                && (! $locked->last_notified_start_at->equalTo($locked->scheduled_start_at)
                    || ! $locked->last_notified_end_at?->equalTo($locked->scheduled_end_at));

            $notification = self::recordNotification(
                $locked, $unloadRequest, $actor, $recipients,
                $changed ? PlantReceptionScheduleNotification::KIND_CHANGED : PlantReceptionScheduleNotification::KIND_SCHEDULED,
                $locked->scheduled_start_at, $locked->scheduled_end_at,
                $changed ? $locked->last_notified_start_at : null, $changed ? $locked->last_notified_end_at : null,
            );

            $locked->forceFill([
                'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
                'has_unnotified_changes' => false,
                'last_notified_at' => $notification->notified_at,
                'last_notified_by' => $actor->id,
                'last_notified_start_at' => $locked->scheduled_start_at,
                'last_notified_end_at' => $locked->scheduled_end_at,
                'updated_by' => $actor->id,
            ])->save();

            self::log($locked, $actor, 'NOTIFIED', $previousStatus, "Agendamiento notificado ({$notification->kind}) a {$recipients->count()} destinatario(s).", [
                'notification_id' => $notification->id,
                'kind' => $notification->kind,
                'to' => self::slotOf($locked),
            ]);

            return $notification;
        });

        self::dispatchMails($notification);

        return $notification;
    }

    /**
     * Quitar una cita Programada (decisión 13, FR-018): la cancela y envía el
     * correo de cancelación en el mismo paso. Sin destinatarios, 422 y no se
     * cancela. `is_active=false`: la solicitud vuelve al panel.
     *
     * El correo dice el horario que conoce el Generador (el último
     * notificado), aunque la planta lo hubiera movido sin notificar.
     */
    public static function cancel(PlantReceptionSchedule $schedule, User $actor, ?string $expectedUpdatedAt = null): PlantReceptionScheduleNotification
    {
        if ($schedule->status !== PlantReceptionSchedule::STATUS_SCHEDULED || ! $schedule->isVigente()) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede cancelar una cita Programada vigente.'],
            ]);
        }

        $notification = DB::transaction(function () use ($schedule, $actor, $expectedUpdatedAt) {
            // T033c (B2): primero la solicitud, luego la cita (mismo orden que create() y el manifiesto).
            $unloadRequest = self::lockUnloadRequestStillOpen($schedule);
            $locked = self::lockUnchanged($schedule, $actor, $expectedUpdatedAt);
            $recipients = self::recipientsOrFail($unloadRequest, includeFormerGenerators: true);

            $notification = self::recordNotification(
                $locked, $unloadRequest, $actor, $recipients, PlantReceptionScheduleNotification::KIND_CANCELLED,
                $locked->last_notified_start_at ?? $locked->scheduled_start_at,
                $locked->last_notified_end_at ?? $locked->scheduled_end_at,
                null, null,
            );

            $locked->forceFill([
                'status' => PlantReceptionSchedule::STATUS_CANCELLED,
                'is_active' => false,
                'has_unnotified_changes' => false,
                'cancelled_at' => $notification->notified_at,
                'cancelled_by' => $actor->id,
                'last_notified_at' => $notification->notified_at,
                'last_notified_by' => $actor->id,
                'updated_by' => $actor->id,
            ])->save();

            self::log($locked, $actor, 'CANCELLED', PlantReceptionSchedule::STATUS_SCHEDULED, "Cita de recepción cancelada y notificada a {$recipients->count()} destinatario(s).", [
                'notification_id' => $notification->id,
                'from' => self::slotOf($locked),
            ]);

            return $notification;
        });

        self::dispatchMails($notification);

        return $notification;
    }

    /**
     * Spec 012 (research R17, decisión del usuario D5, T049): la Solicitud de
     * Descargue volvió a "Enviada" (el transportador reprogramó el recorrido)
     * o se canceló (la planta salió del recorrido o se canceló el recorrido).
     * Una cita solo puede existir sobre una UR Aprobada (RN-RCP-015,
     * `assertUnloadRequestApproved()`), así que la vigente se ANULA; la
     * planta crea una nueva tras reaprobar:
     *   - Borrador (nunca notificada): se anula sin correo;
     *   - Programada: `CANCELLED` + correo de cita cancelada a los
     *     destinatarios de siempre (en una UR agrupada, cada Generador
     *     incluido, R16), por el mismo camino que `cancel()` (decisión 13 de
     *     la spec 010).
     *
     * Método INTERNO: no pasa por `PlantReceptionSchedulePolicy` porque el
     * actor es el transportador, no la planta (lo autoriza
     * `CollectionRoutePolicy` en el llamador); queda en `workflow_logs`.
     * Corre en la transacción del llamador; los correos, después del commit.
     *
     * Spec 016 (aclaración 28): `$silencedGeneratorOrganizationIds` son los
     * Generadores que ya reciben la cancelación de la cita dentro del correo
     * del traspaso; no se les manda además el correo aparte (sí al conductor
     * y a los demás Generadores de la UR). Queda en el `workflow_log`.
     *
     * @param  list<int>  $silencedGeneratorOrganizationIds
     */
    public static function voidForUnloadRequestReset(UnloadRequest $unloadRequest, User $actor, string $reason, array $silencedGeneratorOrganizationIds = []): ?PlantReceptionSchedule
    {
        $schedule = PlantReceptionSchedule::query()
            ->where('unload_request_id', $unloadRequest->id)
            ->where('is_active', true)
            ->lockForUpdate()
            ->first();

        if ($schedule === null) {
            return null;
        }

        if ($schedule->status !== PlantReceptionSchedule::STATUS_SCHEDULED) {
            $previousStatus = $schedule->status;
            $schedule->forceFill(['is_active' => false, 'updated_by' => $actor->id])->save();
            $schedule->delete();

            self::log($schedule, $actor, 'VOIDED', $previousStatus, "Cita de recepción anulada sin notificar: {$reason}", ['from' => self::slotOf($schedule)]);

            return $schedule;
        }

        $recipients = ReceptionScheduleRecipientResolver::resolve($unloadRequest, includeFormerGenerators: true);
        $silenced = $silencedGeneratorOrganizationIds === [] ? 0 : $recipients
            ->filter(fn (array $recipient) => in_array((int) ($recipient['recipient_organization_id'] ?? 0), $silencedGeneratorOrganizationIds, true))
            ->count();

        if ($silenced > 0) {
            $recipients = $recipients
                ->reject(fn (array $recipient) => in_array((int) ($recipient['recipient_organization_id'] ?? 0), $silencedGeneratorOrganizationIds, true))
                ->values();
            $reason .= " ({$silenced} destinatario(s) de los Generadores avisados en el correo del traspaso)";
        }

        $notification = $recipients->isEmpty() ? null : self::recordNotification(
            $schedule, $unloadRequest, $actor, $recipients, PlantReceptionScheduleNotification::KIND_CANCELLED,
            $schedule->last_notified_start_at ?? $schedule->scheduled_start_at,
            $schedule->last_notified_end_at ?? $schedule->scheduled_end_at,
            null, null,
        );

        $schedule->forceFill([
            'status' => PlantReceptionSchedule::STATUS_CANCELLED,
            'is_active' => false,
            'has_unnotified_changes' => false,
            'cancelled_at' => now(),
            'cancelled_by' => $actor->id,
            'last_notified_at' => $notification?->notified_at ?? $schedule->last_notified_at,
            'last_notified_by' => $notification === null ? $schedule->last_notified_by : $actor->id,
            'updated_by' => $actor->id,
        ])->save();

        self::log($schedule, $actor, 'VOIDED', PlantReceptionSchedule::STATUS_SCHEDULED, "Cita de recepción anulada y notificada a {$recipients->count()} destinatario(s): {$reason}", [
            'notification_id' => $notification?->id,
            'from' => self::slotOf($schedule),
        ]);

        if ($notification !== null) {
            DB::afterCommit(fn () => self::dispatchMails($notification));
        }

        return $schedule;
    }

    /**
     * @return Collection<int, array{email: string, user_id: ?int, source: string}>
     */
    private static function recipientsOrFail(UnloadRequest $unloadRequest, bool $includeFormerGenerators = false): Collection
    {
        // Code-review 9: la solicitud ya bloqueada, sin volver a leerla.
        $recipients = ReceptionScheduleRecipientResolver::resolve($unloadRequest, $includeFormerGenerators);

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages([
                'recipients' => ['No hay destinatarios con correo para notificar este agendamiento.'],
            ]);
        }

        return $recipients;
    }

    /**
     * @param  Collection<int, array{email: string, user_id: ?int, source: string}>  $recipients
     */
    private static function recordNotification(
        PlantReceptionSchedule $schedule, UnloadRequest $unloadRequest, User $actor, Collection $recipients, string $kind,
        ?CarbonInterface $slotStart, ?CarbonInterface $slotEnd, ?CarbonInterface $previousStart, ?CarbonInterface $previousEnd,
    ): PlantReceptionScheduleNotification {
        // data-model.md: el envío es de la organización receptora (la cita
        // guarda como tenant el de la solicitud).
        $receivingOrganizationId = $unloadRequest->receivingOrganizationId();

        $notification = PlantReceptionScheduleNotification::query()->create([
            'tenant_organization_id' => $receivingOrganizationId ?? $schedule->tenant_organization_id,
            'plant_reception_schedule_id' => $schedule->id,
            'kind' => $kind,
            'slot_start_at' => $slotStart,
            'slot_end_at' => $slotEnd,
            'previous_start_at' => $previousStart,
            'previous_end_at' => $previousEnd,
            'notified_by' => $actor->id,
            'notified_at' => now(),
        ]);

        $notification->recipients()->createMany($recipients->map(fn (array $recipient) => [
            ...$recipient,
            'status' => PlantReceptionScheduleNotificationRecipient::STATUS_QUEUED,
        ])->all());

        return $notification;
    }

    /**
     * Encola un correo por destinatario, DESPUÉS de confirmar la transacción.
     * Un fallo al encolar no revierte la cita (FR-017): ese destinatario
     * queda FAILED con un código genérico (T033a, M1; QUEUE_UNAVAILABLE si no
     * se reconoce otro) y la planta puede volver a notificar. El detalle de la
     * excepción solo va a `report()`.
     */
    private static function dispatchMails(PlantReceptionScheduleNotification $notification): void
    {
        // Spec 022 (T022 H1, Clarification 19): la bandeja solo para usuarios de
        // las organizaciones que participan en la solicitud (se resuelve dentro
        // del savepoint de la bandeja: un fallo no afecta el correo).
        // Se resuelve una sola vez para todos los destinatarios del envío.
        $participantIds = null;
        $participants = function () use (&$participantIds, $notification): array {
            return $participantIds ??= PlantReceptionSchedule::query()->find($notification->plant_reception_schedule_id)
                ?->unloadRequest?->participatingOrganizationIds() ?? [];
        };

        foreach ($notification->recipients()->get() as $recipient) {
            $mail = new ReceptionScheduleNotification($recipient);

            // Spec 022 (Clarifications 14 y 19): a la cuenta del destinatario si
            // ya es usuario; si solo hay dirección, a los usuarios activos con
            // ella de las organizaciones participantes.
            if ($recipient->user_id !== null) {
                InboxNotifier::deliver($mail, [(int) $recipient->user_id], expectedOrganizationIds: $participants);
            } else {
                InboxNotifier::deliverToEmails([$recipient->email], $mail, expectedOrganizationIds: $participants);
            }

            try {
                Notification::send((new AnonymousNotifiable)->route('mail', $recipient->email), $mail);
            } catch (Throwable $exception) {
                $mail->markFailed($exception, PlantReceptionScheduleNotificationRecipient::ERROR_QUEUE_UNAVAILABLE);
            }
        }
    }

    /**
     * Spec 010 (T033c, revisión de seguridad B2): dentro de la transacción,
     * bloquea la solicitud y revalida que siga Aprobada y sin un manifiesto
     * de descargue activo. Sin esto, una cita podía moverse, notificarse o
     * cancelarse después de rechazar la solicitud o de iniciar el manifiesto.
     */
    private static function lockUnloadRequestStillOpen(PlantReceptionSchedule $schedule): UnloadRequest
    {
        $unloadRequest = UnloadRequest::query()->whereKey($schedule->unload_request_id)->lockForUpdate()->first();
        abort_if($unloadRequest === null, 409, 'La solicitud de descargue ya no existe. Recargue el calendario.');

        self::assertUnloadRequestApproved($unloadRequest);

        if (ManifestUnload::query()->where('unload_request_id', $unloadRequest->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'unload_request_id' => ['La solicitud ya tiene un manifiesto de descargue activo: la cita de recepción no se puede cambiar.'],
            ]);
        }

        return $unloadRequest;
    }

    /**
     * Dentro de la transacción del llamador: bloquea la cita (`lockForUpdate`),
     * la relee y responde 409 si otra petición la cambió desde que se leyó
     * (FR-020). Vuelve a evaluar la Policy sobre la fila bloqueada.
     */
    private static function lockUnchanged(PlantReceptionSchedule $schedule, User $actor, ?string $expectedUpdatedAt = null): PlantReceptionSchedule
    {
        $locked = PlantReceptionSchedule::query()->whereKey($schedule->id)->lockForUpdate()->first();

        $sameInstant = fn (?CarbonInterface $a, ?CarbonInterface $b) => ($a === null && $b === null) || ($a !== null && $b !== null && $a->equalTo($b));

        $unchanged = $locked !== null
            && $locked->status === $schedule->status
            && $locked->is_active === $schedule->is_active
            && $locked->has_unnotified_changes === $schedule->has_unnotified_changes
            && $sameInstant($locked->scheduled_start_at, $schedule->scheduled_start_at)
            && $sameInstant($locked->scheduled_end_at, $schedule->scheduled_end_at)
            && $sameInstant($locked->last_notified_at, $schedule->last_notified_at)
            // Code-review 2: concurrencia optimista -- el `updated_at` que vio
            // el cliente (opcional, por compatibilidad).
            && ($expectedUpdatedAt === null || $sameInstant($locked->updated_at, Carbon::parse($expectedUpdatedAt)));

        abort_unless($unchanged, 409, 'La cita de recepción cambió mientras se procesaba esta acción. Recargue el calendario e intente de nuevo.');
        abort_unless((new PlantReceptionSchedulePolicy)->manage($actor, $locked), 403, 'No tiene acceso a esta cita de recepción.');

        return $locked;
    }

    private static function sameSlot(?CarbonInterface $start, ?CarbonInterface $end, ?CarbonInterface $otherStart, ?CarbonInterface $otherEnd): bool
    {
        return $start !== null && $end !== null && $otherStart !== null && $otherEnd !== null
            && $start->equalTo($otherStart) && $end->equalTo($otherEnd);
    }

    /**
     * Las horas llegan en ISO con el offset del cliente (p. ej. `-05:00`); las
     * columnas son `timestamptz` y la app corre en UTC (FR-019).
     */
    private static function utc(mixed $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value)->utc();
    }

    /**
     * @return array{start: ?string, end: ?string}
     */
    private static function slotOf(PlantReceptionSchedule $schedule): array
    {
        return [
            'start' => $schedule->scheduled_start_at?->toIso8601ZuluString(),
            'end' => $schedule->scheduled_end_at?->toIso8601ZuluString(),
        ];
    }

    private static function assertVigente(PlantReceptionSchedule $schedule, string $message): void
    {
        if (! $schedule->isVigente()) {
            throw ValidationException::withMessages(['status' => [$message]]);
        }
    }

    private static function assertUnloadRequestApproved(UnloadRequest $unloadRequest): void
    {
        $unloadRequest->loadMissing('unloadRequestStatus');

        if ($unloadRequest->unloadRequestStatus?->code !== 'APPROVED') {
            throw ValidationException::withMessages([
                'unload_request_id' => ['Solo se puede programar la recepción de una solicitud Aprobada (RN-RCP-015).'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function log(PlantReceptionSchedule $schedule, User $actor, string $eventCode, ?string $previousStatus, string $description, array $metadata = []): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $schedule->tenant_organization_id,
            'user_id' => $actor->id,
            'process_type' => 'PLANT_RECEPTION_SCHEDULE',
            'process_id' => $schedule->id,
            'event_code' => "PLANT_RECEPTION_SCHEDULE_{$eventCode}",
            'event_name' => "Cita de recepción en planta: {$eventCode}",
            'description' => $description,
            'previous_status' => $previousStatus,
            'new_status' => $schedule->status,
            'metadata' => $metadata,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }
}
