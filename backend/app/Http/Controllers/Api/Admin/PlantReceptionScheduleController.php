<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Policies\PlantReceptionSchedulePolicy;
use App\Services\PlantReceptionSchedulePresenter;
use App\Services\PlantReceptionScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Cita de recepción en planta (`plant_reception_schedules`) sobre una
 * `unload_requests` Aprobada (RN-RCP-015).
 *
 * Spec 010: la programa SOLO la planta receptora (decisión 1) desde el
 * calendario o el detalle de la solicitud. La mecánica vive en
 * `PlantReceptionScheduleService`; este controller autoriza (Policy), valida
 * el horario y traduce HTTP. Se retiraron `counterPropose`, `confirm` y
 * `reschedule` (research R6).
 */
class PlantReceptionScheduleController extends Controller
{
    use LogsSecurityEvents;

    /** Spec 010 (FR-009): duración de la franja, en saltos de 15 minutos. */
    private const SLOT_STEP_SECONDS = 15 * 60;

    private const SLOT_MAX_SECONDS = 24 * 60 * 60;

    /**
     * Calendario de una sede receptora (FR-006, FR-010). `receiving_branch_id`
     * es OBLIGATORIO: el calendario siempre se consulta desde UNA planta.
     *
     * Aislamiento anti-IDOR por fila: la planta (dueña de la sede) ve todas
     * las citas; el lado que pide (transportador o, en la cadena, Subgestor
     * destinatario) solo las suyas y nunca un Borrador (FR-003); el personal
     * de EcoLink, todas. Sin relación -> lista vacía, no 403.
     *
     * Por defecto solo citas vigentes (Borrador y Programada); las
     * canceladas solo con `status=CANCELLED`. Solo de solicitudes Aprobadas y
     * no eliminadas (spec 010 edge case).
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->viewAny($actor), 403, 'No tiene permiso para consultar el calendario de citas de recepción.');

        $data = $request->validate([
            'receiving_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:date_from'],
            // Panel de la cita (2026-11-07): límites como instantes (ISO con
            // zona) contra `scheduled_start_at`.
            'start_from' => ['sometimes', 'nullable', 'date'],
            'start_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:start_from'],
            'status' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', [
                PlantReceptionSchedule::STATUS_DRAFT,
                PlantReceptionSchedule::STATUS_SCHEDULED,
                PlantReceptionSchedule::STATUS_CANCELLED,
            ])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $status = $data['status'] ?? null;

        $schedules = PlantReceptionSchedule::query()
            ->where('receiving_branch_id', $data['receiving_branch_id'])
            // Spec 015 (T038a, aclaración 17): la cita de una UR ya Recibida
            // sigue visible como histórica de la cita cumplida.
            ->whereHas('unloadRequest', fn (Builder $query) => $query->whereHas('unloadRequestStatus', fn (Builder $query) => $query->whereIn('code', ['APPROVED', 'RECEIVED'])))
            ->when(
                $status === PlantReceptionSchedule::STATUS_CANCELLED,
                fn (Builder $query) => $query->where('status', PlantReceptionSchedule::STATUS_CANCELLED),
                fn (Builder $query) => $query->where('is_active', true)->whereIn('status', $status === null ? PlantReceptionSchedule::VIGENTE_STATUSES : [$status]),
            )
            ->when(! $actor->isPlatformStaff(), fn (Builder $query) => $this->scopeVisibleTo($query, $actor))
            ->when($data['date_from'] ?? null, fn ($query, $dateFrom) => $query->whereDate('scheduled_date', '>=', $dateFrom))
            ->when($data['date_to'] ?? null, fn ($query, $dateTo) => $query->whereDate('scheduled_date', '<=', $dateTo))
            // Code-review 3: el rango visible se filtra por SOLAPAMIENTO --
            // una franja que empieza antes y termina dentro también se ve.
            ->when($data['start_from'] ?? null, fn ($query, $startFrom) => $query->where('scheduled_end_at', '>', Carbon::parse($startFrom)->utc()))
            ->when($data['start_to'] ?? null, fn ($query, $startTo) => $query->where('scheduled_start_at', '<', Carbon::parse($startTo)->utc()))
            ->with(PlantReceptionSchedulePresenter::RELATIONS)
            ->orderBy('scheduled_start_at')
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 15);

        return response()->json($schedules->through(fn (PlantReceptionSchedule $schedule) => PlantReceptionSchedulePresenter::present($schedule, $actor)));
    }

    /**
     * Code-review 10: sedes del selector del calendario, en una sola consulta
     * (`distinct`), en vez de recorrer todas las páginas de `unload-requests`.
     *   - la planta: sus propias sedes activas (`own = true`), si la
     *     organización puede recibir residuos (Gestor o Subgestor,
     *     `Organization::canEvaluateTreatments()`);
     *   - el lado que pide (transportador, Subgestor de la cadena) y el
     *     Generador de una recolección (decisión 16): las sedes receptoras de
     *     sus solicitudes Aprobadas (`own = false`);
     *   - el personal de EcoLink manda `organization_id` y recibe las sedes
     *     de esa organización, como si fuera la planta.
     * Un actor sin tenant recibe lista vacía.
     */
    public function branches(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->viewAny($actor), 403, 'No tiene permiso para consultar el calendario de citas de recepción.');

        $data = $request->validate([
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer', 'exists:organizations,id'],
        ]);

        $tenantId = $actor->isPlatformStaff() ? (int) $data['organization_id'] : $actor->tenant_organization_id;

        if ($tenantId === null) {
            return response()->json(['branches' => []]);
        }

        $canReceive = Organization::query()->find($tenantId)?->canEvaluateTreatments() ?? false;

        $branches = Branch::query()
            ->join('organizations', 'organizations.id', '=', 'branches.organization_id')
            ->whereNull('branches.deleted_at')
            ->where(function (Builder $query) use ($tenantId, $actor, $canReceive) {
                // Las sedes propias solo si la organización PUEDE recibir
                // residuos: Gestor (`can_treat_waste`) o Subgestor, el mismo
                // criterio que `Organization::canEvaluateTreatments()`. Una
                // planta nueva las ve; un Generador puro no las ve como
                // receptoras.
                $query->where(fn (Builder $query) => $query
                    ->where('branches.organization_id', $tenantId)
                    ->where('branches.is_active', true)
                    ->when(! $canReceive, fn (Builder $query) => $query->whereRaw('1 = 0')));

                if ($actor->isPlatformStaff()) {
                    return;
                }

                $query->orWhereExists(fn ($query) => $query->selectRaw('1')
                    ->from('unload_requests as u')
                    ->join('unload_request_statuses as st', 'st.id', '=', 'u.unload_request_status_id')
                    ->leftJoin('branches as origin', 'origin.id', '=', 'u.origin_branch_id')
                    ->whereColumn('u.receiving_branch_id', 'branches.id')
                    ->whereNull('u.deleted_at')
                    ->where('st.code', 'APPROVED')
                    ->where(fn ($query) => $query
                        ->where('u.carrier_organization_id', $tenantId)
                        ->orWhere('u.target_organization_id', $tenantId)
                        // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en una UR de recorrido.
                        ->orWhere(fn ($query) => $query->whereNull('u.transport_route_id')->where('origin.organization_id', $tenantId))));
            })
            ->select(['branches.id', 'branches.name', 'branches.organization_id', 'organizations.legal_name'])
            ->selectRaw('(branches.organization_id = ?) as own', [$tenantId])
            ->distinct()
            ->orderByDesc('own')
            ->orderBy('organizations.legal_name')
            ->orderBy('branches.name')
            ->toBase()
            ->get();

        return response()->json([
            'branches' => $branches->map(fn (object $branch) => [
                'id' => (int) $branch->id,
                'name' => $branch->name,
                'organization' => ['id' => (int) $branch->organization_id, 'legal_name' => $branch->legal_name],
                'own' => (bool) $branch->own,
            ])->values()->all(),
        ]);
    }

    /**
     * La cita VIGENTE de una solicitud, si existe. Al lado que pide no se le
     * muestra un Borrador (FR-003): responde `null`, como si no hubiera cita.
     */
    public function show(Request $request, UnloadRequest $unloadRequest): JsonResponse
    {
        $actor = $request->user();
        abort_unless($unloadRequest->isAccessibleBy($actor) && $actor->hasPermission('plant_reception_schedules.read'), 403, 'No tiene acceso a la cita de recepción de esta solicitud.');

        $schedule = $unloadRequest->activeReceptionSchedule()->with(PlantReceptionSchedulePresenter::RELATIONS)->first();

        if ($schedule !== null && ! (new PlantReceptionSchedulePolicy)->view($actor, $schedule)) {
            $schedule = null;
        }

        return response()->json(['plant_reception_schedule' => $schedule === null ? null : PlantReceptionSchedulePresenter::present($schedule, $actor)]);
    }

    /**
     * Crea la cita en Borrador (FR-009, FR-012). Solo la planta receptora.
     */
    public function store(Request $request, UnloadRequest $unloadRequest): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->proposeOn($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $slot = $this->validatedSlot($request, $unloadRequest);
        $schedule = PlantReceptionScheduleService::create($unloadRequest, $actor, $slot);

        $this->logSecurityEvent(
            $request, 'PLANT_RECEPTION_SCHEDULE_CREATED', 'SUCCESS',
            "Cita de recepción creada en Borrador para la solicitud '{$unloadRequest->request_number}'.", $actor,
            ['plant_reception_schedule_id' => $schedule->id, 'unload_request_id' => $unloadRequest->id],
        );

        return response()->json(['plant_reception_schedule' => PlantReceptionSchedulePresenter::present($schedule->fresh(PlantReceptionSchedulePresenter::RELATIONS), $actor)], 201);
    }

    /**
     * Mueve o redimensiona la cita (FR-009). Si estaba Programada, queda con
     * cambios sin notificar (FR-005).
     */
    public function update(Request $request, PlantReceptionSchedule $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->manage($actor, $schedule), 403, 'No tiene acceso a esta cita de recepción.');

        $slot = $this->validatedSlot($request, $schedule->unloadRequest()->firstOrFail(), $schedule);
        $schedule = PlantReceptionScheduleService::move($schedule, $actor, $slot, $this->expectedUpdatedAt($request));

        $this->logSecurityEvent(
            $request, 'PLANT_RECEPTION_SCHEDULE_MOVED', 'SUCCESS',
            "Horario de la cita de recepción #{$schedule->id} cambiado.", $actor,
            ['plant_reception_schedule_id' => $schedule->id],
        );

        return response()->json(['plant_reception_schedule' => PlantReceptionSchedulePresenter::present($schedule->load(PlantReceptionSchedulePresenter::RELATIONS), $actor)]);
    }

    /**
     * "Notificar agendamiento" (FR-014): Borrador -> Programada, o reenvío /
     * aviso de cambio. Responde la cita y el envío, con los correos
     * enmascarados. 422 si no hay destinatarios (FR-016).
     */
    public function notify(Request $request, PlantReceptionSchedule $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->manage($actor, $schedule), 403, 'No tiene acceso a esta cita de recepción.');

        $notification = PlantReceptionScheduleService::notify($schedule, $actor, $this->expectedUpdatedAt($request));

        $this->logSecurityEvent(
            $request, 'PLANT_RECEPTION_SCHEDULE_NOTIFIED', 'SUCCESS',
            "Agendamiento de la cita de recepción #{$schedule->id} notificado ({$notification->kind}).", $actor,
            ['plant_reception_schedule_id' => $schedule->id, 'notification_id' => $notification->id],
        );

        return response()->json([
            'plant_reception_schedule' => PlantReceptionSchedulePresenter::present($schedule->fresh(PlantReceptionSchedulePresenter::RELATIONS), $actor),
            'notification' => PlantReceptionSchedulePresenter::presentNotification($notification, $actor),
        ]);
    }

    /**
     * Historial de envíos de la cita, el último primero (research R3). Solo
     * para la receptora y el personal de EcoLink; los correos enmascarados
     * salvo para el personal de EcoLink.
     */
    public function notifications(Request $request, PlantReceptionSchedule $schedule): JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->viewNotifications($actor, $schedule), 403, 'No tiene acceso al historial de envíos de esta cita.');

        // Code-review 8: destinatarios y zona de la planta precargados.
        $notifications = $schedule->notifications()->with(['recipients', 'schedule.receivingBranch.organization'])->get();

        return response()->json([
            'notifications' => $notifications->map(fn (PlantReceptionScheduleNotification $notification) => PlantReceptionSchedulePresenter::presentNotification($notification, $actor))->all(),
        ]);
    }

    /**
     * Quita la cita (FR-011, FR-012):
     *   - en Borrador se borra (lógico) y responde 204;
     *   - Programada: "Cancelar y notificar" en un paso (decisión 13,
     *     FR-018). Responde 200 con la cita cancelada y el envío; 422 sin
     *     destinatarios, y en ese caso no se cancela.
     */
    public function destroy(Request $request, PlantReceptionSchedule $schedule): Response|JsonResponse
    {
        $actor = $request->user();
        abort_unless((new PlantReceptionSchedulePolicy)->manage($actor, $schedule), 403, 'No tiene acceso a esta cita de recepción.');

        $expectedUpdatedAt = $this->expectedUpdatedAt($request);

        if ($schedule->status === PlantReceptionSchedule::STATUS_SCHEDULED) {
            $notification = PlantReceptionScheduleService::cancel($schedule, $actor, $expectedUpdatedAt);

            $this->logSecurityEvent(
                $request, 'PLANT_RECEPTION_SCHEDULE_CANCELLED', 'SUCCESS',
                "Cita de recepción #{$schedule->id} cancelada y notificada.", $actor,
                ['plant_reception_schedule_id' => $schedule->id, 'notification_id' => $notification->id],
            );

            return response()->json([
                'plant_reception_schedule' => PlantReceptionSchedulePresenter::present($schedule->fresh(PlantReceptionSchedulePresenter::RELATIONS), $actor),
                'notification' => PlantReceptionSchedulePresenter::presentNotification($notification, $actor),
            ]);
        }

        PlantReceptionScheduleService::removeDraft($schedule, $actor, $expectedUpdatedAt);

        $this->logSecurityEvent(
            $request, 'PLANT_RECEPTION_SCHEDULE_REMOVED', 'SUCCESS',
            "Borrador de la cita de recepción #{$schedule->id} quitado.", $actor,
            ['plant_reception_schedule_id' => $schedule->id],
        );

        return response()->noContent();
    }

    /**
     * Fila por fila: la planta ve todo lo de su sede; el lado que pide solo
     * sus solicitudes y nunca un Borrador (FR-003).
     *
     * Hallazgo ALTO (especialista-seguridad, 2026-07-20): un actor con
     * `tenant_organization_id=NULL` produciría `carrier_organization_id IS
     * NULL` (columna NULLABLE, D-PRG-02) -- fuga cross-tenant. Lista vacía.
     */
    private function scopeVisibleTo(Builder $query, User $actor): void
    {
        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $query) use ($tenantId) {
            $query->whereHas('receivingBranch', fn (Builder $query) => $query->where('organization_id', $tenantId))
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', '!=', PlantReceptionSchedule::STATUS_DRAFT)
                    ->whereHas('unloadRequest', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                        ->where('carrier_organization_id', $tenantId)
                        // Spec 010 (decisión 10): el Subgestor de la cadena ve la cita.
                        ->orWhere('target_organization_id', $tenantId)
                        // Spec 010 (decisión 16, T033f): el Generador dueño de la
                        // sede de origen (recolección), en solo lectura.
                        // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en una UR de recorrido.
                        ->orWhere(fn (Builder $query) => $query
                            ->whereNull('transport_route_id')
                            ->whereHas('originBranch', fn (Builder $query) => $query->where('organization_id', $tenantId))))));
        });
    }

    /**
     * Reglas del horario (FR-009, FR-019, research R6):
     *   - el inicio no puede haber pasado;
     *   - la duración va de 15 minutos a 24 horas, en múltiplos de 15 minutos;
     *   - la fecha es el día LOCAL de inicio, en la zona del offset recibido.
     *
     * @return array{scheduled_date: string, scheduled_start_at: string, scheduled_end_at: string}
     */
    private function validatedSlot(Request $request, UnloadRequest $unloadRequest, ?PlantReceptionSchedule $current = null): array
    {
        $data = $request->validate([
            'scheduled_date' => ['required', 'date'],
            'scheduled_start_at' => ['required', 'date'],
            'scheduled_end_at' => ['required', 'date', 'after:scheduled_start_at'],
        ]);

        $start = Carbon::parse($data['scheduled_start_at']);
        $end = Carbon::parse($data['scheduled_end_at']);
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        $errors = [];

        // Code-review 1: el día de la cita es el día LOCAL DE LA PLANTA en que
        // empieza (FR-019), no el del offset que mande el cliente -- en Z, una
        // franja de las 19:00 en Bogotá ya es el día siguiente.
        $unloadRequest->loadMissing('receivingBranch.organization');
        $timezone = $unloadRequest->receivingBranch?->organization?->timezone ?: Organization::DEFAULT_TIMEZONE;

        if (Carbon::parse($data['scheduled_date'])->toDateString() !== $start->copy()->setTimezone($timezone)->toDateString()) {
            $errors['scheduled_date'] = ['La fecha debe ser el mismo día en que empieza la franja, en la hora local de la planta.'];
        }

        // Code-review 4: una cita en curso se puede editar si no se cambia su
        // inicio; el fin, en ese caso, debe seguir en el futuro.
        $keepsStart = $current?->scheduled_start_at !== null && $current->scheduled_start_at->equalTo($start);

        if ($keepsStart && ! $end->isFuture()) {
            $errors['scheduled_end_at'] = ['La franja de una cita en curso debe terminar en el futuro.'];
        } elseif (! $keepsStart && $start->isPast()) {
            $errors['scheduled_start_at'] = ['La cita no puede empezar en una hora que ya pasó.'];
        }

        if ($seconds < self::SLOT_STEP_SECONDS || $seconds > self::SLOT_MAX_SECONDS || $seconds % self::SLOT_STEP_SECONDS !== 0) {
            $errors['scheduled_end_at'] ??= ['La franja debe durar entre 15 minutos y 24 horas, en saltos de 15 minutos.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    /**
     * Code-review 2 (FR-020): `expected_updated_at` es el `updated_at` de la
     * cita que vio el cliente. Si viene y no coincide con el vigente dentro
     * del bloqueo, el servicio responde 409. Opcional, por compatibilidad.
     */
    private function expectedUpdatedAt(Request $request): ?string
    {
        return $request->validate([
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ])['expected_updated_at'] ?? null;
    }
}
