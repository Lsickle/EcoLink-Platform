<?php

namespace App\Services\Notifications;

use App\Jobs\WriteInboxNotifications;
use App\Models\NotificationEvent;
use App\Models\User;
use App\Notifications\Contracts\InboxNotification;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 022 (research R2 y R3; FR-004, FR-007): deja en la bandeja el aviso
 * de una notificación de negocio, además del correo. Lo llaman los puntos
 * de envío con sus destinatarios:
 *
 *   - `deliverToOrganization()`: TODOS los usuarios activos de la
 *     organización con el permiso, también los de correo placeholder (el
 *     correo los excluye, la bandeja no). Sin usuarios, nada: no hay
 *     equivalente al correo de respaldo de la organización.
 *   - `deliver()`: usuarios concretos (rol, usuario, vínculo), si siguen
 *     activos.
 *   - `deliverToEmails()`: usuarios activos con esa dirección, sin distinguir
 *     mayúsculas (Clarification 14); una dirección externa no deja fila.
 *
 * `$expectedOrganizationIds` (T022 H1, Clarification 19): si se pasa, se
 * descartan los destinatarios cuya organización ACTUAL no esté en la lista
 * (lista vacía = nadie). Por dirección debe pasarse siempre: una dirección
 * compartida no puede llevar el aviso a otra organización. Acepta un
 * closure para que la consulta de las organizaciones corra también dentro
 * del savepoint.
 *
 * Spec 023 (research R3, R4; FR-002, FR-004, FR-008): el texto sale de la
 * plantilla vigente del aviso (`notification_templates`), con respaldo al
 * texto por defecto si falla al armarse (`TemplateRenderer`). Un aviso
 * inactivo no deja nada en la bandeja; el correo no pasa por aquí y no
 * cambia (Clarification 15).
 *
 * Spec 023 (research R5; FR-010, FR-011): en `deliverToOrganization()`, si
 * el aviso admite roles y tiene roles elegidos, la bandeja va solo a los
 * usuarios del permiso que además tienen alguno de esos roles; si nadie
 * cumple, a todos los del permiso. `deliver()` y `deliverToEmails()`
 * (destinatarios fijos) no cambian.
 *
 * La organización de cada fila es la ACTUAL de cada usuario
 * (`users.tenant_organization_id`). Un tipo inactivo o no sembrado no deja
 * nada. Cualquier fallo se reporta y no se propaga: nunca afecta la acción
 * ni el correo. Las consultas van en un savepoint (T022 H3): un error de
 * PostgreSQL no deja abortada la transacción del llamador.
 */
final class InboxNotifier
{
    public static function deliverToOrganization(int $organizationId, string $permissionCode, InboxNotification $notification): void
    {
        self::safely(fn () => self::queue(
            $notification,
            User::activeUsersInOrganizationWithPermission($organizationId, $permissionCode)->pluck('id')->all(),
            $permissionCode,
            // Revisión de seguridad I3: aunque la consulta ya filtra por la
            // organización, la entrega lo vuelve a exigir con la actual.
            expectedOrganizationIds: [$organizationId],
            narrowByRoles: true,
        ));
    }

    /**
     * Spec 029 (avisos repetidos): como `deliverToOrganization()` para quienes
     * tienen ALGUNO de los permisos, con UNA entrega por usuario: cada uno
     * queda con el primer permiso de la lista que tiene (la fila de la bandeja
     * se ve mientras lo conserve). El filtro por roles se aplica una vez sobre
     * todos.
     *
     * @param  list<string>  $permissionCodes  en orden de preferencia
     */
    public static function deliverToOrganizationAny(int $organizationId, array $permissionCodes, InboxNotification $notification): void
    {
        self::safely(function () use ($organizationId, $permissionCodes, $notification) {
            $permissionByUser = [];

            foreach (array_values(array_unique($permissionCodes)) as $permissionCode) {
                foreach (User::activeUsersInOrganizationWithPermission($organizationId, $permissionCode)->pluck('id') as $userId) {
                    $permissionByUser[(int) $userId] ??= $permissionCode;
                }
            }

            self::queue(
                $notification,
                array_keys($permissionByUser),
                null,
                expectedOrganizationIds: [$organizationId],
                narrowByRoles: true,
                permissionByUser: $permissionByUser,
            );
        });
    }

    /**
     * @param  iterable<int, User|int>  $users
     * @param  list<int>|Closure(): list<int>|null  $expectedOrganizationIds
     */
    public static function deliver(InboxNotification $notification, iterable $users, ?string $permissionCode = null, array|Closure|null $expectedOrganizationIds = null): void
    {
        self::safely(fn () => self::queue(
            $notification,
            collect($users)->map(fn (User|int $user) => $user instanceof User ? $user->id : $user)->all(),
            $permissionCode,
            $expectedOrganizationIds,
        ));
    }

    /**
     * @param  iterable<int, string|null>  $emails
     * @param  list<int>|Closure(): list<int>|null  $expectedOrganizationIds
     */
    public static function deliverToEmails(iterable $emails, InboxNotification $notification, array|Closure|null $expectedOrganizationIds = null): void
    {
        self::safely(function () use ($emails, $notification, $expectedOrganizationIds) {
            $normalized = collect($emails)
                ->filter(fn (?string $email) => filled($email))
                ->map(fn (string $email) => Str::lower(trim($email)))
                ->unique()
                ->values()
                ->all();

            if ($normalized === []) {
                return;
            }

            self::queue($notification, User::query()->whereIn(DB::raw('LOWER(email)'), $normalized)->pluck('id')->all(), null, $expectedOrganizationIds);
        });
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<int, string>  $permissionByUser  si viene, el permiso de cada usuario (un trabajo por permiso)
     */
    private static function queue(InboxNotification $notification, array $userIds, ?string $permissionCode, array|Closure|null $expectedOrganizationIds = null, bool $narrowByRoles = false, array $permissionByUser = []): void
    {
        if ($userIds === []) {
            return;
        }

        $message = $notification->toInbox();
        $event = NotificationEvent::query()->where('code', $message->eventCode)->first();

        if ($event === null) {
            Log::warning('Tipo de aviso sin sembrar en notification_events.', ['event_code' => $message->eventCode]);

            return;
        }

        if (! $event->is_active) {
            return;
        }

        $template = $event->template()->with('roles:id')->first();

        if ($narrowByRoles && $event->acceptsRoles() && $template !== null && $template->roles->isNotEmpty()) {
            $userIds = self::narrowByRoles($userIds, $template->roles->pluck('id')->all());
        }

        $recipients = self::activeRecipients($userIds, $expectedOrganizationIds instanceof Closure ? $expectedOrganizationIds() : $expectedOrganizationIds);

        if ($recipients->isEmpty()) {
            return;
        }

        // Spec 023 (R3, FR-004, FR-008): el texto vigente de la plantilla, con
        // respaldo al texto por defecto. Una carga por evento, no por destinatario.
        $text = TemplateRenderer::renderWithFallback($template, $event, $message);

        $groups = $permissionByUser === []
            ? [[$permissionCode, $recipients->all()]]
            : $recipients->groupBy(fn (array $recipient) => $permissionByUser[$recipient['user_id']] ?? '')
                ->map(fn ($group, string $code) => [$code === '' ? null : $code, $group->values()->all()])->values()->all();

        foreach ($groups as [$groupPermission, $groupRecipients]) {
            $job = new WriteInboxNotifications(
                notificationEventId: $event->id,
                eventCode: $event->code,
                eventKey: $message->eventKey,
                title: $text['title'],
                body: $text['body'],
                entityType: $message->entityType,
                entityUuid: $message->entityUuid,
                href: $message->href,
                permissionCode: $groupPermission,
                recipients: $groupRecipients,
            );

            // Después del commit de la acción y fuera de ella: si encolar falla, se
            // reporta y la acción ya confirmada no se entera (FR-004). `dispatch()`
            // devuelve un `PendingDispatch` que encola en su destructor: se descarta
            // DENTRO del `rescue()` para que un fallo al encolar no escape de él.
            DB::afterCommit(function () use ($job): void {
                rescue(function () use ($job): void {
                    dispatch($job);
                });
            });
        }
    }

    /**
     * Spec 023 (research R5; FR-010, Clarification 13): de los usuarios que
     * ya tienen el permiso, los que además tienen alguno de los roles
     * elegidos con una asignación vigente (activa, sin borrar, sin vencer) a
     * un rol activo. Nunca agrega a nadie: si el filtro deja vacío, siguen
     * todos los del permiso. Solo la bandeja; el correo no pasa por aquí.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $roleIds
     * @return list<int>
     */
    private static function narrowByRoles(array $userIds, array $roleIds): array
    {
        $narrowed = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereIn('user_roles.user_id', $userIds)
            ->whereIn('user_roles.role_id', $roleIds)
            ->where('user_roles.is_active', true)
            ->whereNull('user_roles.deleted_at')
            ->where(fn ($q) => $q->whereNull('user_roles.expires_at')->orWhere('user_roles.expires_at', '>', now()))
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->distinct()
            ->pluck('user_roles.user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $narrowed === [] ? $userIds : $narrowed;
    }

    /**
     * Usuarios que siguen activos y tienen organización, con la actual; si
     * se indican, solo los de las organizaciones esperadas (T022 H1).
     *
     * @param  list<int>  $userIds
     * @param  list<int>|null  $expectedOrganizationIds
     * @return Collection<int, array{user_id: int, tenant_organization_id: int}>
     */
    private static function activeRecipients(array $userIds, ?array $expectedOrganizationIds): Collection
    {
        if ($expectedOrganizationIds !== null && $expectedOrganizationIds === []) {
            return collect();
        }

        return User::query()
            ->whereKey(array_values(array_unique($userIds)))
            ->where('is_active', true)
            ->whereNotNull('tenant_organization_id')
            ->when($expectedOrganizationIds !== null, fn ($query) => $query->whereIn('tenant_organization_id', array_values(array_unique($expectedOrganizationIds))))
            ->orderBy('id')
            ->get(['id', 'tenant_organization_id'])
            ->map(fn (User $user) => ['user_id' => (int) $user->id, 'tenant_organization_id' => (int) $user->tenant_organization_id])
            ->values();
    }

    /**
     * T022 H3: la resolución, la carga del tipo y `toInbox()` van en
     * `DB::transaction()`: dentro de la transacción del llamador es un
     * savepoint, y un error de PostgreSQL se revierte hasta él sin dejar
     * abortada la acción. El `afterCommit` del despacho sube al nivel del
     * llamador al liberar el savepoint.
     */
    private static function safely(callable $deliver): void
    {
        try {
            DB::transaction(fn () => $deliver());
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
