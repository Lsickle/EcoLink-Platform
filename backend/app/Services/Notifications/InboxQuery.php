<?php

namespace App\Services\Notifications;

use App\Models\InboxNotification;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Spec 022 (research R4; FR-008, FR-013, FR-016): única puerta de lectura
 * de la bandeja. Una notificación es visible solo si es del usuario, de su
 * organización ACTUAL y, si tiene permiso, el usuario lo conserva (misma
 * cadena y vigencias que `User::queryPermission()`, como subconsulta para
 * no consultar fila por fila). Lo demás no se muestra ni cuenta: una ajena
 * o invisible responde 404 igual que una inexistente.
 */
final class InboxQuery
{
    public const LATEST_LIMIT = 10;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_UNREAD = 'unread';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_UNREAD, self::STATUS_ARCHIVED];

    /** @return Builder<InboxNotification> */
    public static function visibleTo(User $user): Builder
    {
        return InboxNotification::query()
            ->where('inbox_notifications.user_id', $user->id)
            ->where('inbox_notifications.tenant_organization_id', $user->tenant_organization_id)
            ->where(fn (Builder $query) => $query
                ->whereNull('inbox_notifications.permission_code')
                ->orWhereIn('inbox_notifications.permission_code', self::grantedPermissionCodes($user)));
    }

    public static function unreadCount(User $user): int
    {
        return self::visibleTo($user)->whereNull('read_at')->whereNull('archived_at')->count();
    }

    /** @return Collection<int, InboxNotification> */
    public static function latest(User $user): Collection
    {
        return self::visibleTo($user)
            ->whereNull('archived_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::LATEST_LIMIT)
            ->with('event:id,code,category')
            ->get();
    }

    /**
     * @param  array{status?: string|null, category?: string|null, from?: string|null, to?: string|null}  $filters  `from`/`to` son fechas (Y-m-d) en America/Bogota
     */
    public static function paginate(User $user, array $filters, int $perPage): LengthAwarePaginator
    {
        $timezone = 'America/Bogota';

        return self::visibleTo($user)
            ->when(($filters['status'] ?? self::STATUS_ACTIVE) === self::STATUS_ACTIVE, fn (Builder $query) => $query->whereNull('archived_at'))
            ->when(($filters['status'] ?? null) === self::STATUS_UNREAD, fn (Builder $query) => $query->whereNull('read_at')->whereNull('archived_at'))
            ->when(($filters['status'] ?? null) === self::STATUS_ARCHIVED, fn (Builder $query) => $query->whereNotNull('archived_at'))
            ->when(filled($filters['category'] ?? null), fn (Builder $query) => $query->whereHas('event', fn (Builder $event) => $event->where('category', $filters['category'])))
            ->when(filled($filters['from'] ?? null), fn (Builder $query) => $query->where('created_at', '>=', Carbon::parse($filters['from'], $timezone)->startOfDay()->utc()))
            ->when(filled($filters['to'] ?? null), fn (Builder $query) => $query->where('created_at', '<', Carbon::parse($filters['to'], $timezone)->addDay()->startOfDay()->utc()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->with('event:id,code,category')
            ->paginate($perPage);
    }

    /**
     * Módulos presentes en la bandeja visible del usuario, para el filtro.
     *
     * @return list<string>
     */
    public static function categories(User $user): array
    {
        return self::visibleTo($user)
            ->join('notification_events', 'notification_events.id', '=', 'inbox_notifications.notification_event_id')
            ->distinct()
            ->orderBy('notification_events.category')
            ->pluck('notification_events.category')
            ->all();
    }

    /** Subconsulta de los códigos de permiso vigentes del usuario (RN-028; T022 H6: la misma cadena que `hasPermission()`). */
    private static function grantedPermissionCodes(User $user): QueryBuilder
    {
        return User::grantedPermissionsQuery($user->id)->select('permissions.code');
    }
}
