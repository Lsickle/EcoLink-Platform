<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreviewNotificationTemplateRequest;
use App\Http\Requests\Admin\RestoreNotificationTemplateRequest;
use App\Http\Requests\Admin\UpdateNotificationEventRequest;
use App\Http\Resources\NotificationEventResource;
use App\Http\Resources\NotificationEventRowResource;
use App\Http\Resources\NotificationTemplateVersionResource;
use App\Models\NotificationEvent;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\SecurityEventLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Spec 023 (contracts §1–§7; CU-055, CU-056; FR-001–FR-017): administración
 * de la bandeja de los avisos de negocio, solo para el staff ADMINISTRADOR
 * de EcoLink. Todo otro actor y todo código inexistente responden el mismo
 * 404 (`NotificationEventPolicy`), antes de validar el cuerpo
 * (`AuthorizesNotificationEvent`). Nada de esto cambia los correos
 * (Clarification 14).
 */
class NotificationEventController extends Controller
{
    private const TEST_PER_MINUTE = 10;

    /**
     * Contracts §1 (FR-001): los avisos por módulo y nombre. Filtros
     * `category`, `active` (`1`/`0`/`true`/`false`) y `criticality`;
     * `meta.categories`, todos los módulos del catálogo.
     */
    public function index(Request $request): JsonResponse
    {
        if (! Gate::forUser($request->user())->allows('viewAny', NotificationEvent::class)) {
            abort(404, NotificationEvent::NOT_FOUND_MESSAGE);
        }

        $categories = NotificationEvent::query()->distinct()->orderBy('category')->pluck('category')->all();
        $filters = $request->validate([
            'category' => ['sometimes', 'nullable', 'string', Rule::in($categories)],
            'active' => ['sometimes', 'nullable', Rule::in(['1', '0', 'true', 'false'])],
            'criticality' => ['sometimes', 'nullable', 'string', Rule::in(NotificationEvent::CRITICALITIES)],
        ]);

        $events = NotificationEvent::query()
            ->when(filled($filters['category'] ?? null), fn (Builder $query) => $query->where('category', $filters['category']))
            ->when(filled($filters['active'] ?? null), fn (Builder $query) => $query->where('is_active', in_array($filters['active'], ['1', 'true'], true)))
            ->when(filled($filters['criticality'] ?? null), fn (Builder $query) => $query->where('criticality', $filters['criticality']))
            ->with(NotificationEventRowResource::RELATIONS)
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => NotificationEventRowResource::collection($events)->resolve($request),
            'meta' => ['categories' => $categories],
        ]);
    }

    /** Contracts §2. */
    public function show(Request $request, string $code): JsonResponse
    {
        return $this->detail($this->findOrFail($request, $code, 'view'), $request);
    }

    /** Contracts §3. */
    public function update(UpdateNotificationEventRequest $request, string $code): JsonResponse
    {
        $event = NotificationTemplateService::update(
            $request->notificationEvent(),
            $request->user(),
            $request->integer('expected_version'),
            $request->safe()->only(NotificationTemplateService::FIELDS),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($event, $request);
    }

    /** Contracts §4 (FR-007). */
    public function preview(PreviewNotificationTemplateRequest $request, string $code): JsonResponse
    {
        return response()->json(['data' => NotificationTemplateService::preview(
            $request->notificationEvent(),
            (string) $request->validated('title'),
            (string) $request->validated('body'),
        )]);
    }

    /**
     * Contracts §5 (FR-007, R7): 10 pruebas por minuto por usuario. El
     * limitador va aquí, DESPUÉS de autorizar y validar (revisión de código
     * 3): quien no tiene acceso recibe siempre el 404, nunca un 429 que
     * delate la ruta.
     */
    public function test(PreviewNotificationTemplateRequest $request, string $code): JsonResponse
    {
        $key = 'notification-template-test:'.$request->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::TEST_PER_MINUTE)) {
            throw new ThrottleRequestsException('Demasiadas notificaciones de prueba. Espere un momento e intente de nuevo.', headers: [
                'Retry-After' => RateLimiter::availableIn($key),
            ]);
        }

        RateLimiter::hit($key, 60);

        $notification = NotificationTemplateService::sendTest(
            $request->notificationEvent(),
            $request->user(),
            $request->validated('title'),
            $request->validated('body'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return response()->json(['data' => ['uuid' => $notification->uuid]], 201);
    }

    /** Contracts §6 (FR-013): de la más reciente a la más antigua. */
    public function versions(Request $request, string $code): JsonResponse
    {
        $event = $this->findOrFail($request, $code, 'view');
        $versions = $event->template()->first()?->versions()->with('createdBy.person')->get() ?? collect();

        return response()->json(['data' => NotificationTemplateVersionResource::list($versions, $request)]);
    }

    /** Contracts §7 (FR-013, FR-015). */
    public function restore(RestoreNotificationTemplateRequest $request, string $code, string $version): JsonResponse
    {
        abort_unless(ctype_digit($version), 404, 'No se encontró la versión del aviso.');

        $event = NotificationTemplateService::restore(
            $request->notificationEvent(),
            $request->user(),
            (int) $version,
            $request->integer('expected_version'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($event, $request);
    }

    private function findOrFail(Request $request, string $code, string $ability): NotificationEvent
    {
        $event = NotificationEvent::query()->where('code', $code)->first();

        if ($event === null || ! Gate::forUser($request->user())->allows($ability, $event)) {
            abort(404, NotificationEvent::NOT_FOUND_MESSAGE);
        }

        return $event;
    }

    private function detail(NotificationEvent $event, Request $request): JsonResponse
    {
        $event->load('template.roles');

        return response()->json(['data' => (new NotificationEventResource($event))->resolve($request)]);
    }
}
