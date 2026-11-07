<?php

namespace App\Services;

use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\WorkflowLog;
use App\Policies\PlantReceptionSchedulePolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fase 4 "Cita de Recepción en Planta (bilateral)" -- capa de servicio
 * propia (D-PRG-02, decisión #2 del enunciado de esta tarea) para la lógica
 * de propuesta/contrapropuesta/confirmación de `plant_reception_schedules`,
 * NO el motor de Workflow genérico (`status` es VARCHAR libre, ver docblock
 * del modelo/migración) -- mismo criterio que `ServiceRequestApprovalService`
 * frente al agregado cabecera<->ítems (D-S27).
 *
 * Un `WorkflowLog` de auditoría en CADA transición relevante (propose/
 * counterPropose/confirm/reschedule), con `process_type=PLANT_RECEPTION_SCHEDULE`
 * -- mismo patrón sin excepción ya aplicado en Fases 1-3 (gap detectado y
 * corregido 3 veces, instrucción explícita de esta tarea de NO repetirlo).
 *
 * Métodos ESTÁTICOS -- mismo criterio ya establecido en este proyecto para
 * clases de `App\Services` sin estado de instancia.
 */
class PlantReceptionScheduleService
{
    /**
     * Crea la PRIMERA propuesta de franja para una `unload_requests` YA
     * Aprobada (RN-RCP-015) -- solo puede haber, como máximo, UNA fila
     * `is_active=true` por `unload_request_id` (índice único parcial
     * `plant_reception_schedules_active_unique`).
     */
    public static function propose(UnloadRequest $unloadRequest, User $actor, array $data): PlantReceptionSchedule
    {
        self::assertUnloadRequestApproved($unloadRequest);

        if ($unloadRequest->activeReceptionSchedule()->exists()) {
            throw ValidationException::withMessages([
                'unload_request_id' => ['Ya existe una franja vigente para esta solicitud. Use contraproponer/confirmar en vez de proponer de nuevo.'],
            ]);
        }

        $role = self::resolveActorRole($unloadRequest, $actor);

        return DB::transaction(function () use ($unloadRequest, $actor, $data, $role) {
            // Panel de la cita (2026-11-07): la solicitud se bloquea y se
            // relee -- dos propuestas simultáneas no deben pasar las dos el
            // chequeo de "no hay franja vigente".
            $lockedRequest = UnloadRequest::query()->whereKey($unloadRequest->id)->lockForUpdate()->firstOrFail();
            self::assertUnloadRequestApproved($lockedRequest);
            abort_unless((new PlantReceptionSchedulePolicy)->proposeOn($actor, $lockedRequest), 403, 'No tiene acceso a esta solicitud de descargue.');
            abort_if($lockedRequest->activeReceptionSchedule()->exists(), 409, 'Otra persona ya propuso una franja para esta solicitud. Recargue la cita.');

            // `status`/`version_number`/`parent_schedule_id` se retiran
            // deliberadamente del $fillable del modelo -- `create()` (mass
            // assignment) los descartaría en SILENCIO, dejando el atributo en
            // memoria en NULL aunque la columna tenga DEFAULT en la BD (mismo
            // riesgo documentado en `HasUuid`). Se construye con `fill()` +
            // `forceFill()` en vez de `::create()`.
            $schedule = new PlantReceptionSchedule;
            $schedule->fill([
                'tenant_organization_id' => $unloadRequest->tenant_organization_id,
                'unload_request_id' => $unloadRequest->id,
                'receiving_branch_id' => $unloadRequest->receiving_branch_id,
                'dock_location_id' => $data['dock_location_id'] ?? null,
                'scheduled_date' => $data['scheduled_date'],
                'scheduled_start_at' => self::utc($data['scheduled_start_at']),
                'scheduled_end_at' => self::utc($data['scheduled_end_at']),
                'proposed_by_role' => $role,
                'proposed_by_user_id' => $actor->id,
                'proposed_at' => now(),
                'is_active' => true,
            ]);
            $schedule->forceFill([
                'status' => PlantReceptionSchedule::STATUS_PROPOSED,
                'version_number' => 1,
                'parent_schedule_id' => null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $schedule->save();

            self::logTransition($schedule, $actor, 'PROPOSED', "Franja propuesta por primera vez para la solicitud '{$unloadRequest->request_number}'.");

            return $schedule;
        });
    }

    /**
     * La OTRA parte contrapropone una franja distinta -- alcanzable desde
     * `PROPOSED`/`COUNTER_PROPOSED` (permite re-contrapropuesta si la
     * negociación sigue abierta). FLAG explícito (ambigüedad de negocio NO
     * resuelta, ver resumen de esta tarea): no se impone alternancia
     * estricta de turno (que el mismo lado no pueda contra-proponerse a sí
     * mismo) -- cualquiera de los 2 lados accesibles puede invocarlo
     * mientras la franja no esté Confirmada/Superada.
     */
    public static function counterPropose(PlantReceptionSchedule $schedule, User $actor, array $data): PlantReceptionSchedule
    {
        self::assertCounterProposable($schedule);

        return DB::transaction(function () use ($schedule, $actor, $data) {
            $locked = self::lockUnchanged($schedule, $actor);
            $role = self::resolveActorRole($locked->unloadRequest()->firstOrFail(), $actor);

            $locked->forceFill([
                'counter_proposed_date' => $data['counter_proposed_date'],
                'counter_proposed_start_at' => self::utc($data['counter_proposed_start_at']),
                'counter_proposed_end_at' => self::utc($data['counter_proposed_end_at']),
                'counter_proposed_by' => $actor->id,
                // Panel de la cita (2026-11-07): de qué lado viene la
                // contrapropuesta, sin depender del usuario.
                'counter_proposed_by_role' => $role,
                'counter_proposed_at' => now(),
                'status' => PlantReceptionSchedule::STATUS_COUNTER_PROPOSED,
                'updated_by' => $actor->id,
            ])->save();

            self::logTransition($locked, $actor, 'COUNTER_PROPOSED', 'Franja contrapropuesta.');

            return $locked->fresh();
        });
    }

    /**
     * Cualquiera de las 2 partes acepta la franja VIGENTE -- la propuesta
     * original (`status=PROPOSED`) o la contrapropuesta (`status=COUNTER_PROPOSED`,
     * en cuyo caso los valores `counter_proposed_*` se PROMUEVEN a
     * `scheduled_*`, que pasan a representar siempre la franja acordada
     * final).
     *
     * Hallazgo Alto (revisión de seguridad, 2026-07-19): antes de este fix,
     * el MISMO lado que hizo la última propuesta/contrapropuesta vigente
     * podía confirmarla él mismo -- una "confirmación" unilateral, pese a
     * que el `WorkflowLog` afirmaba literalmente "confirmada por ambas
     * partes" (un registro de auditoría falso). `assertActorIsOppositeSideOfLastProposal()`
     * exige que el actor sea una "parte distinta" de quien hizo la última
     * propuesta/contrapropuesta vigente -- ver el docblock de ese método para
     * el criterio exacto (por organización o por usuario, según el caso; el
     * criterio cambió el 2026-07-20 tras un deadlock real en Modalidad 1
     * reproducido en verificación E2E manual).
     */
    public static function confirm(PlantReceptionSchedule $schedule, User $actor): PlantReceptionSchedule
    {
        if (! in_array($schedule->status, [PlantReceptionSchedule::STATUS_PROPOSED, PlantReceptionSchedule::STATUS_COUNTER_PROPOSED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede confirmar una franja Propuesta o Contrapropuesta.'],
            ]);
        }

        self::assertActorIsOppositeSideOfLastProposal($schedule, $actor);

        return DB::transaction(function () use ($schedule, $actor) {
            // Panel de la cita (2026-11-07): sobre la fila bloqueada, otra vez
            // la regla de "la otra parte" -- la última propuesta pudo cambiar.
            $schedule = self::lockUnchanged($schedule, $actor);
            self::assertActorIsOppositeSideOfLastProposal($schedule, $actor);

            $attributes = [
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
                'status' => PlantReceptionSchedule::STATUS_CONFIRMED,
                'updated_by' => $actor->id,
            ];

            if ($schedule->status === PlantReceptionSchedule::STATUS_COUNTER_PROPOSED) {
                $attributes['scheduled_date'] = $schedule->counter_proposed_date;
                $attributes['scheduled_start_at'] = $schedule->counter_proposed_start_at;
                $attributes['scheduled_end_at'] = $schedule->counter_proposed_end_at;
            }

            $schedule->forceFill($attributes)->save();

            self::logTransition($schedule, $actor, 'CONFIRMED', self::confirmationDescription($actor));

            return $schedule->fresh();
        });
    }

    /**
     * Reprograma una franja YA Confirmada -- apaga la fila anterior
     * (`SUPERSEDED`, `is_active=false`) y crea una fila NUEVA con
     * `parent_schedule_id` apuntando a la anterior, `version_number`
     * incrementado, en estado `PROPOSED` (arranca una negociación nueva).
     */
    public static function reschedule(PlantReceptionSchedule $schedule, User $actor, array $data): PlantReceptionSchedule
    {
        if ($schedule->status !== PlantReceptionSchedule::STATUS_CONFIRMED) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede reprogramar una franja ya Confirmada.'],
            ]);
        }

        $unloadRequest = $schedule->unloadRequest()->firstOrFail();
        $role = self::resolveActorRole($unloadRequest, $actor);

        return DB::transaction(function () use ($schedule, $actor, $data, $unloadRequest, $role) {
            $schedule = self::lockUnchanged($schedule, $actor);

            $schedule->forceFill([
                'status' => PlantReceptionSchedule::STATUS_SUPERSEDED,
                'is_active' => false,
                'reschedule_reason' => $data['reschedule_reason'] ?? $schedule->reschedule_reason,
                'updated_by' => $actor->id,
            ])->save();

            // Mismo criterio que `propose()`: `fill()` + `forceFill()` en vez
            // de `::create()`, para que los atributos GUARDADOS
            // (`status`/`version_number`/`parent_schedule_id`) SÍ queden en
            // memoria (no solo en la BD vía DEFAULT).
            $newSchedule = new PlantReceptionSchedule;
            $newSchedule->fill([
                'tenant_organization_id' => $schedule->tenant_organization_id,
                'unload_request_id' => $unloadRequest->id,
                'receiving_branch_id' => $unloadRequest->receiving_branch_id,
                'dock_location_id' => $data['dock_location_id'] ?? $schedule->dock_location_id,
                'scheduled_date' => $data['scheduled_date'],
                'scheduled_start_at' => self::utc($data['scheduled_start_at']),
                'scheduled_end_at' => self::utc($data['scheduled_end_at']),
                'proposed_by_role' => $role,
                'proposed_by_user_id' => $actor->id,
                'proposed_at' => now(),
                'reschedule_reason' => $data['reschedule_reason'] ?? null,
                'is_active' => true,
            ]);
            $newSchedule->forceFill([
                'status' => PlantReceptionSchedule::STATUS_PROPOSED,
                'version_number' => $schedule->version_number + 1,
                'parent_schedule_id' => $schedule->id,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $newSchedule->save();

            self::logTransition($newSchedule, $actor, 'RESCHEDULED', "Reprogramación de la franja #{$schedule->id} (versión {$newSchedule->version_number}).");

            return $newSchedule;
        });
    }

    /**
     * Panel de la cita (2026-11-07), mismo patrón que
     * `UnloadRequestWorkflowService::transition()`: dentro de la transacción
     * del llamador, bloquea la franja (`lockForUpdate`), la relee y responde
     * 409 si otra petición la cambió desde que se leyó (estado, vigencia o
     * la última propuesta o contrapropuesta). Vuelve a evaluar la Policy
     * sobre la fila bloqueada.
     */
    private static function lockUnchanged(PlantReceptionSchedule $schedule, User $actor): PlantReceptionSchedule
    {
        $locked = PlantReceptionSchedule::query()->whereKey($schedule->id)->lockForUpdate()->firstOrFail();

        $sameInstant = fn ($a, $b) => ($a === null && $b === null) || ($a !== null && $b !== null && $a->equalTo($b));

        $unchanged = $locked->status === $schedule->status
            && $locked->is_active === $schedule->is_active
            && (int) $locked->counter_proposed_by === (int) $schedule->counter_proposed_by
            && $sameInstant($locked->counter_proposed_at, $schedule->counter_proposed_at)
            && $sameInstant($locked->proposed_at, $schedule->proposed_at);

        abort_unless($unchanged, 409, 'La franja de recepción cambió mientras se procesaba esta acción. Recargue la cita e intente de nuevo.');
        abort_unless((new PlantReceptionSchedulePolicy)->manage($actor, $locked), 403, 'No tiene acceso a esta cita de recepción.');

        return $locked;
    }

    /**
     * Panel de la cita (2026-11-07): las horas llegan en ISO con el offset
     * del cliente (p. ej. `-05:00`); las columnas son `timestamptz` y la app
     * corre en UTC. Eloquent las formatea sin zona, así que se convierten a
     * UTC antes de guardar.
     */
    private static function utc(mixed $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value)->utc();
    }

    private static function assertUnloadRequestApproved(UnloadRequest $unloadRequest): void
    {
        $unloadRequest->loadMissing('unloadRequestStatus');

        if ($unloadRequest->unloadRequestStatus?->code !== 'APPROVED') {
            throw ValidationException::withMessages([
                'unload_request_id' => ['Solo se puede proponer una franja de recepción sobre una solicitud Aprobada (RN-RCP-015).'],
            ]);
        }
    }

    private static function assertCounterProposable(PlantReceptionSchedule $schedule): void
    {
        if (! in_array($schedule->status, [PlantReceptionSchedule::STATUS_PROPOSED, PlantReceptionSchedule::STATUS_COUNTER_PROPOSED], true)) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede contraproponer una franja Propuesta o Contrapropuesta vigente.'],
            ]);
        }
    }

    /**
     * Deriva el rol de negocio de quien propone/contrapropone/reprograma,
     * a partir de a QUÉ ORGANIZACIÓN pertenece el actor (nunca aceptado del
     * payload del cliente, evita que un actor se auto-asigne un rol de
     * negocio que no le corresponde) -- valores del DDL
     * (`LOGISTICS_COORDINATOR`/`GENERATOR`/`RECEPTION_COORDINATOR`).
     */
    private static function resolveActorRole(UnloadRequest $unloadRequest, User $actor): string
    {
        if (! $actor->isPlatformStaff() && $unloadRequest->receivingOrganizationId() === $actor->tenant_organization_id) {
            return PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR;
        }

        // Spec 009 (decisión 14): el Subgestor destinatario de la US3 se
        // registra con su propio rol, nunca como Generador.
        if ($unloadRequest->isIntermediaryActor($actor)) {
            return PlantReceptionSchedule::ROLE_INTERMEDIARY;
        }

        if ($unloadRequest->service_modality === UnloadRequest::MODALITY_SELF_TRANSPORT) {
            return PlantReceptionSchedule::ROLE_GENERATOR;
        }

        return PlantReceptionSchedule::ROLE_LOGISTICS_COORDINATOR;
    }

    /**
     * Anti-auto-confirmación (hallazgo Alto, 2026-07-19; corregido
     * 2026-07-20 tras un deadlock real reproducido en verificación E2E
     * manual, ver más abajo). Platform staff SIEMPRE pasa -- mismo criterio
     * ya usado en `ManifestLoadSignatureService::assertActorCanSign()`/
     * `resolveActorRole()` de esta misma clase (un actor de plataforma no
     * tiene "lado organizacional" propio que pueda entrar en conflicto, actúa
     * como override universal).
     *
     * Para el resto, el criterio de "parte distinta" depende de si
     * `carrier_organization_id` y la organización receptora
     * (`receivingOrganizationId()`) de la `unload_request` asociada son la
     * MISMA organización o no:
     *
     * - Organizaciones DISTINTAS (negociación bilateral real entre 2
     *   empresas): la protección es por ORGANIZACIÓN -- ningún actor de la
     *   organización que hizo la última propuesta/contrapropuesta puede
     *   confirmar, debe ser alguien de la organización contraria. Criterio
     *   original, sin cambios.
     * - MISMA organización en ambos lados (Modalidad 1 / D-PRG-01 -- el
     *   Gestor recoge con su propia flota y entrega en su propia planta, el
     *   escenario MÁS COMÚN del negocio): comparar por organización deja
     *   SIN NINGÚN usuario posible que pueda confirmar jamás -- deadlock
     *   permanente, reproducido en vivo en la verificación E2E de esta
     *   sesión. Aquí la protección real es por USUARIO -- segregación de
     *   funciones dentro de la misma organización (p.ej. el Coordinador
     *   Logístico propone, el Coordinador de Recepción de la misma empresa
     *   confirma): un usuario DISTINTO al que propuso/contrapropuso sí puede
     *   confirmar, el mismo usuario no.
     *
     * En ambos casos, si el proponente/contraproponente vigente no se pudo
     * resolver (usuario ya no existe), se omite el chequeo en vez de
     * bloquear una confirmación legítima sin evidencia real de
     * auto-confirmación.
     */
    private static function assertActorIsOppositeSideOfLastProposal(PlantReceptionSchedule $schedule, User $actor): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $lastProposerUserId = self::lastProposingUserId($schedule);

        if ($lastProposerUserId === null) {
            return;
        }

        if (self::isSameOrganizationOnBothSides($schedule)) {
            if ($actor->id === $lastProposerUserId) {
                throw ValidationException::withMessages([
                    'confirmed_by' => ['No puede confirmar esta franja: es el mismo usuario que realizó la última propuesta o contrapropuesta vigente. Debe confirmarla otro usuario de la organización (segregación de funciones).'],
                ]);
            }

            return;
        }

        // Spec 009 (decisión 14, T044a): la "otra parte" es el otro LADO de la
        // cita, no solo otra organización. El Generador y el Subgestor de la
        // US3 están del mismo lado: ninguno confirma lo que propuso el otro.
        $unloadRequest = $schedule->unloadRequest()->firstOrFail();
        $lastProposer = User::query()->find($lastProposerUserId);
        $lastProposerSide = $lastProposer === null ? null : $unloadRequest->receptionScheduleSideOf($lastProposer);
        $actorSide = $unloadRequest->receptionScheduleSideOf($actor);

        if ($lastProposerSide !== null && $lastProposerSide === $actorSide) {
            throw ValidationException::withMessages([
                'confirmed_by' => ['No puede confirmar esta franja: está del mismo lado que quien realizó la última propuesta o contrapropuesta vigente. Debe confirmarla la otra parte.'],
            ]);
        }

        // Respaldo del criterio original: misma organización, aunque no se
        // haya podido resolver el lado.
        if ($lastProposer?->tenant_organization_id !== null && $lastProposer->tenant_organization_id === $actor->tenant_organization_id) {
            throw ValidationException::withMessages([
                'confirmed_by' => ['No puede confirmar esta franja: pertenece a la misma organización que realizó la última propuesta o contrapropuesta vigente. Debe confirmarla la otra parte.'],
            ]);
        }
    }

    /**
     * Usuario que hizo la última propuesta VIGENTE -- si la franja está
     * `COUNTER_PROPOSED`, es `counter_proposed_by`; en cualquier otro caso
     * alcanzable aquí (`PROPOSED`), es `proposed_by_user_id`.
     */
    private static function lastProposingUserId(PlantReceptionSchedule $schedule): ?int
    {
        return $schedule->status === PlantReceptionSchedule::STATUS_COUNTER_PROPOSED
            ? $schedule->counter_proposed_by
            : $schedule->proposed_by_user_id;
    }

    /**
     * `true` cuando `carrier_organization_id` y la organización receptora de
     * la `unload_request` asociada son la MISMA -- Modalidad 1 (D-PRG-01).
     * `carrier_organization_id` es NULLABLE (D-PRG-02, caso "anticipada"): si
     * es NULL, nunca puede coincidir con la organización receptora, así que
     * cae naturalmente en el criterio de "organizaciones distintas".
     */
    private static function isSameOrganizationOnBothSides(PlantReceptionSchedule $schedule): bool
    {
        $unloadRequest = $schedule->unloadRequest()->firstOrFail();

        return $unloadRequest->carrier_organization_id !== null
            && $unloadRequest->carrier_organization_id === $unloadRequest->receivingOrganizationId();
    }

    /**
     * Corrige el texto genérico "confirmada por ambas partes" (falso -- solo
     * participa UN actor en la llamada a `confirm()`) por una descripción que
     * refleja quién confirmó realmente.
     */
    private static function confirmationDescription(User $actor): string
    {
        if ($actor->isPlatformStaff()) {
            return 'Franja confirmada por un usuario de plataforma (EcoLink), en representación de una de las partes.';
        }

        $actor->loadMissing('tenantOrganization');
        $organizationLabel = $actor->tenantOrganization?->legal_name ?? "organización #{$actor->tenant_organization_id}";

        return "Franja confirmada por {$organizationLabel}.";
    }

    private static function logTransition(PlantReceptionSchedule $schedule, User $actor, string $eventCode, string $description): void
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
            'previous_status' => null,
            'new_status' => $schedule->status,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }
}
