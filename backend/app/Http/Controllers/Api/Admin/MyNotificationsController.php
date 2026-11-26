<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateMyNotificationRequest;
use App\Http\Resources\InboxNotificationResource;
use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\User;
use App\Services\Notifications\InboxQuery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Spec 022 (contracts/api.md; FR-008, FR-009, FR-011, FR-013, FR-016): la
 * bandeja del usuario autenticado. Sin permiso adicional: cada usuario
 * activo tiene la suya, también el staff (solo lo que le llega a él). Todo
 * pasa por `InboxQuery` (usuario + organización actual + permiso vigente);
 * una notificación ajena o invisible responde el mismo 404 que una
 * inexistente. Las acciones sobre la propia bandeja no se auditan (R9).
 */
class MyNotificationsController extends Controller
{
    /** GET me/notifications/summary (contracts §1): la consulta periódica de la campana. */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'unread_count' => InboxQuery::unreadCount($user),
            'latest' => InboxNotificationResource::collection(InboxQuery::latest($user))->resolve($request),
        ]]);
    }

    /**
     * GET me/notifications (contracts §2, FR-010): `status` active (por
     * defecto, no archivadas) | unread | archived, `category` (módulo),
     * `from`/`to` (fechas de America/Bogota, inclusivas), `per_page` <= 50.
     * `meta.categories`: módulos presentes en la bandeja visible, sin filtros.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(InboxQuery::STATUSES)],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(NotificationEvent::query()->distinct()->pluck('category')->all())],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();

        return InboxNotificationResource::collection(InboxQuery::paginate($user, $filters, (int) ($filters['per_page'] ?? 20)))
            ->additional(['meta' => ['categories' => InboxQuery::categories($user)]]);
    }

    /** PATCH me/notifications/{uuid} (contracts §3). */
    public function update(UpdateMyNotificationRequest $request, string $uuid): JsonResponse
    {
        $notification = $this->findVisible($request->user(), $uuid);
        $archived = $request->has('archived') ? $request->boolean('archived') : $notification->archived_at !== null;
        // Archivar marca también leída (FR-011).
        $read = $request->has('read') ? $request->boolean('read') : ($archived || $notification->read_at !== null);

        if ($archived && ! $read) {
            throw ValidationException::withMessages(['read' => ['Una notificación archivada queda leída: desarchívela para marcarla como no leída.']]);
        }

        $notification->forceFill([
            'read_at' => $read ? ($notification->read_at ?? now()) : null,
            'archived_at' => $archived ? ($notification->archived_at ?? now()) : null,
        ])->save();

        return response()->json(['data' => (new InboxNotificationResource($notification->load('event:id,code,category')))->resolve($request)]);
    }

    /** POST me/notifications/read-all (contracts §4): solo las visibles del actor. */
    public function readAll(Request $request): JsonResponse
    {
        $updated = InboxQuery::visibleTo($request->user())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $updated]]);
    }

    private function findVisible(User $user, string $uuid): InboxNotification
    {
        $notification = Str::isUuid($uuid) ? InboxQuery::visibleTo($user)->where('uuid', $uuid)->first() : null;

        if ($notification === null) {
            throw (new ModelNotFoundException)->setModel(InboxNotification::class);
        }

        return $notification;
    }
}
