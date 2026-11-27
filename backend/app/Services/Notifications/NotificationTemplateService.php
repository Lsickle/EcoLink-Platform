<?php

namespace App\Services\Notifications;

use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use App\Models\NotificationTemplateVersion;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Inbox\InboxMessage;
use App\Rules\InboxPlainText;
use App\Services\SecurityEventLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 023 (research R3–R7, R9; FR-002–FR-008, FR-013–FR-015): única
 * escritura de la administración de la bandeja de un aviso.
 *
 *   - `update()`: texto, activación y criticidad con la plantilla y el aviso
 *     bloqueados y `expected_version` (409 `TEMPLATE_CHANGED`). Cada cambio
 *     real sube la versión, deja una instantánea en
 *     `notification_template_versions` y se audita sin el texto. Un guardado
 *     sin cambios no crea versión.
 *   - `preview()` / `sendTest()`: el texto (guardado o no) con los ejemplos
 *     de las variables; la prueba va solo a la bandeja del actor, con
 *     `is_test`, sin enlace ni permiso (R7).
 *
 * Nada de esto toca el correo (Clarification 14–16).
 */
final class NotificationTemplateService
{
    public const FIELDS = ['title', 'body', 'is_active', 'criticality', 'role_ids'];

    /** B4: "cerca del límite" = queda menos del 20 % de margen. */
    private const NEAR_LIMIT = 0.8;

    /**
     * @param  array{title?: string, body?: string, is_active?: bool, criticality?: string, role_ids?: list<int>}  $changes
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function update(NotificationEvent $event, User $actor, int $expectedVersion, array $changes, array $context): NotificationEvent
    {
        return DB::transaction(function () use ($event, $actor, $expectedVersion, $changes, $context) {
            [$event, $template] = self::lock($event, $expectedVersion);

            $current = self::snapshot($event, $template);
            $next = [...$current, ...array_intersect_key($changes, array_flip(self::FIELDS))];
            // Revisión de código 4: `1`/`"1"` del request no es un cambio frente a `true`.
            $next['is_active'] = (bool) $next['is_active'];
            $next['role_ids'] = self::normalizeRoleIds($next['role_ids']);

            self::assertValid($event, $current, $next);

            $changed = self::changedFields($current, $next);

            if ($changed === []) {
                return $event;
            }

            self::apply($event, $template, $next, $actor, NotificationTemplateVersion::REASON_EDIT);

            SecurityEventLogger::log($context, 'NOTIFICATION_TEMPLATE_UPDATED', 'SUCCESS', 'Se actualizó la configuración de un aviso de la bandeja de notificaciones.', $actor, [
                'event_code' => $event->code,
                'version' => $template->version,
                'changed' => $changed,
            ]);

            return $event;
        });
    }

    /**
     * FR-013 (R6; decisión del usuario 2026-11-26): copia SOLO el texto
     * (título y cuerpo) de una versión anterior; la activación, la
     * criticidad y los roles actuales se mantienen. Crea una versión nueva
     * `RESTORE` con la configuración resultante. El texto se revalida contra
     * las variables que el aviso ofrece hoy (422 `UNKNOWN_VARIABLE`).
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function restore(NotificationEvent $event, User $actor, int $versionNumber, int $expectedVersion, array $context): NotificationEvent
    {
        return DB::transaction(function () use ($event, $actor, $versionNumber, $expectedVersion, $context) {
            [$event, $template] = self::lock($event, $expectedVersion);

            $source = $template->versions()->where('version', $versionNumber)->first()
                ?? abort(404, 'No se encontró la versión del aviso.');

            $current = self::snapshot($event, $template);
            $next = [...$current, 'title' => $source->title, 'body' => $source->body];

            self::assertPlainText(['title' => $next['title'], 'body' => $next['body']]);
            self::assertVariables($event, ['title' => $next['title'], 'body' => $next['body']]);
            self::apply($event, $template, $next, $actor, NotificationTemplateVersion::REASON_RESTORE, $source->version);

            SecurityEventLogger::log($context, 'NOTIFICATION_TEMPLATE_RESTORED', 'SUCCESS', 'Se restauró una versión anterior de un aviso de la bandeja de notificaciones.', $actor, [
                'event_code' => $event->code,
                'version' => $template->version,
                'restored_from_version' => $source->version,
            ]);

            return $event;
        });
    }

    /**
     * FR-007 (revisión de seguridad B4): el texto con los datos de ejemplo,
     * tal como se verá en la campana, SIN recortar, con su largo y si queda
     * a menos del 20 % del límite (o lo pasa).
     *
     * @return array{title: string, body: string, length: array{title: int, body: int}, near_limit: bool}
     */
    public static function preview(NotificationEvent $event, string $title, string $body): array
    {
        self::assertVariables($event, ['title' => $title, 'body' => $body]);

        $params = self::exampleParams($event);
        $rendered = ['title' => InboxMessage::substitute($title, $params), 'body' => InboxMessage::substitute($body, $params)];
        $length = ['title' => mb_strlen($rendered['title']), 'body' => mb_strlen($rendered['body'])];

        return [
            ...$rendered,
            'length' => $length,
            'near_limit' => $length['title'] > TemplateRenderer::TITLE_MAX * self::NEAR_LIMIT
                || $length['body'] > TemplateRenderer::BODY_MAX * self::NEAR_LIMIT,
        ];
    }

    /**
     * FR-007 (R7): notificación de prueba en la bandeja del actor. Sin
     * `title`/`body`, el texto vigente.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function sendTest(NotificationEvent $event, User $actor, ?string $title, ?string $body, array $context): InboxNotification
    {
        $template = $event->template()->first();
        $text = self::preview($event, $title ?? $template?->title ?? $event->default_title, $body ?? $template?->body ?? $event->default_body);

        // B4: la prueba no recorta; si el texto armado no cabe, se rechaza (en
        // un envío real saldría el texto por defecto, FR-008).
        foreach (['title' => TemplateRenderer::TITLE_MAX, 'body' => TemplateRenderer::BODY_MAX] as $field => $max) {
            if ($text['length'][$field] > $max) {
                throw CodedUnprocessable::because('RENDERED_TOO_LONG', $field, "Con los datos de ejemplo el texto pasa de {$max} caracteres.", [
                    'length' => $text['length'],
                ]);
            }
        }

        $notification = InboxNotification::query()->forceCreate([
            'user_id' => $actor->id,
            'tenant_organization_id' => $actor->tenant_organization_id,
            'notification_event_id' => $event->id,
            'permission_code' => null,
            'event_key' => 'test:'.$event->code.':'.Str::uuid(),
            'title' => $text['title'],
            'body' => $text['body'],
            'entity_type' => null,
            'entity_uuid' => null,
            'href' => null,
            'is_test' => true,
            'created_at' => now(),
        ]);

        SecurityEventLogger::log($context, 'NOTIFICATION_TEMPLATE_TEST_SENT', 'SUCCESS', 'Se envió una notificación de prueba a la bandeja propia.', $actor, [
            'event_code' => $event->code,
        ]);

        return $notification;
    }

    /**
     * Aviso y plantilla bloqueados; la versión esperada debe ser la vigente.
     *
     * @return array{0: NotificationEvent, 1: NotificationTemplate}
     */
    private static function lock(NotificationEvent $event, int $expectedVersion): array
    {
        $template = NotificationTemplate::query()
            ->where('notification_event_id', $event->id)
            ->where('channel', NotificationTemplate::CHANNEL_IN_APP)
            ->lockForUpdate()
            ->firstOrFail();
        $event = NotificationEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

        if ($template->version !== $expectedVersion) {
            throw CodedConflict::because('TEMPLATE_CHANGED', 'expected_version', 'El aviso cambió mientras lo editaba. Recargue para ver la versión vigente.', [
                'current_version' => $template->version,
            ]);
        }

        return [$event, $template];
    }

    /** @return array{title: string, body: string, is_active: bool, criticality: string, role_ids: list<int>} */
    private static function snapshot(NotificationEvent $event, NotificationTemplate $template): array
    {
        return [
            'title' => $template->title,
            'body' => $template->body,
            'is_active' => (bool) $event->is_active,
            'criticality' => $event->criticality,
            'role_ids' => self::normalizeRoleIds($template->roles()->pluck('roles.id')->all()),
        ];
    }

    /**
     * @param  array<int, int|string>  $roleIds
     * @return list<int>
     */
    private static function normalizeRoleIds(array $roleIds): array
    {
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        sort($roleIds);

        return $roleIds;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $next
     * @return list<string>
     */
    private static function changedFields(array $current, array $next): array
    {
        return array_values(array_filter(array_keys($current), fn (string $field) => $current[$field] !== $next[$field]));
    }

    /**
     * @param  array{title: string, body: string, is_active: bool, criticality: string, role_ids: list<int>}  $current
     * @param  array{title: string, body: string, is_active: bool, criticality: string, role_ids: list<int>}  $next
     */
    private static function assertValid(NotificationEvent $event, array $current, array $next): void
    {
        // Solo lo que cambia: una
        // variable retirada o un rol desactivado después no bloquean cambiar
        // lo demás; el texto vigente inválido ya sale con el respaldo (FR-008).
        self::assertVariables($event, array_filter(
            ['title' => $next['title'], 'body' => $next['body']],
            fn (string $text, string $field) => ($current[$field] ?? null) !== $text,
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($next['role_ids'] !== $current['role_ids']) {
            self::assertRoles($event, $next['role_ids'], $current['role_ids']);
        }

        if ($next['criticality'] === NotificationEvent::CRITICAL && ! $next['is_active']) {
            throw CodedUnprocessable::because('CRITICAL_CANNOT_BE_DISABLED', 'is_active', 'Un aviso crítico no se puede desactivar: primero quítele la marca de crítico.');
        }
    }

    /**
     * R5 (FR-010, FR-012): roles solo en avisos por permiso y solo de la
     * lista de elegibles. Se validan solo los AGREGADOS respecto de los
     * actuales (revisión de código 1): conservar o quitar un rol elegido que
     * después se desactivó se permite; la entrega ya lo ignora.
     *
     * @param  list<int>  $roleIds
     * @param  list<int>  $currentRoleIds
     */
    private static function assertRoles(NotificationEvent $event, array $roleIds, array $currentRoleIds): void
    {
        $added = array_values(array_diff($roleIds, $currentRoleIds));

        if ($added === []) {
            return;
        }

        if (! $event->acceptsRoles()) {
            throw CodedUnprocessable::because('RECIPIENTS_FIXED', 'role_ids', 'Este aviso va a destinatarios fijos: no se le pueden elegir roles.');
        }

        $unknown = array_values(array_diff($added, self::availableRoles()->pluck('id')->map(fn ($id) => (int) $id)->all()));

        if ($unknown !== []) {
            throw CodedUnprocessable::because('UNKNOWN_ROLE', 'role_ids', 'Alguno de los roles elegidos no existe o no se puede elegir.', [
                'role_ids' => $unknown,
            ]);
        }
    }

    /**
     * 422 `UNKNOWN_VARIABLE` (FR-006): `variables` = nombres que el aviso no
     * ofrece; `malformed` = hay llaves sueltas, vacías o mal formadas.
     *
     * @param  array<string, string>  $texts
     */
    private static function assertVariables(NotificationEvent $event, array $texts): void
    {
        $unknown = [];
        $malformed = false;
        $field = null;

        foreach ($texts as $name => $text) {
            $found = TemplateRenderer::inspect($text, $event->variableNames());

            if ($found['unknown'] !== [] || $found['malformed']) {
                $field ??= $name;
                $unknown = [...$unknown, ...$found['unknown']];
                $malformed = $malformed || $found['malformed'];
            }
        }

        if ($field === null) {
            return;
        }

        $unknown = array_values(array_unique($unknown));
        $message = $unknown === []
            ? 'El texto tiene llaves { } sueltas o mal formadas: cada variable va como {nombre}.'
            : 'El texto usa variables que este aviso no ofrece: '.implode(', ', $unknown).'.';

        throw CodedUnprocessable::because('UNKNOWN_VARIABLE', $field, $message, [
            'variables' => $unknown,
            'malformed' => $malformed,
        ]);
    }

    /** @param  array{title: string, body: string, is_active: bool, criticality: string, role_ids: list<int>}  $next */
    private static function apply(NotificationEvent $event, NotificationTemplate $template, array $next, User $actor, string $reason, ?int $restoredFrom = null): void
    {
        $event->forceFill(['is_active' => $next['is_active'], 'criticality' => $next['criticality']])->save();
        $template->forceFill([
            'title' => $next['title'],
            'body' => $next['body'],
            'version' => $template->version + 1,
            'updated_by' => $actor->id,
        ])->save();
        $template->roles()->sync($next['role_ids']);

        NotificationTemplateVersion::query()->forceCreate([
            'notification_template_id' => $template->id,
            'version' => $template->version,
            'title' => $next['title'],
            'body' => $next['body'],
            'is_active' => $next['is_active'],
            'criticality' => $next['criticality'],
            'role_ids' => $next['role_ids'],
            'reason' => $reason,
            'restored_from_version' => $restoredFrom,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * R5: roles elegibles para la bandeja, los de sistema de la plataforma
     * activos (Assumptions: Administrador, Operaciones, Logística, Técnico
     * ambiental, Conductor/Auxiliar).
     *
     * @return Collection<int, Role>
     */
    public static function availableRoles(): Collection
    {
        return Role::query()
            ->where('is_system', true)
            ->whereNull('tenant_organization_id')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);
    }

    /** @return array<string, string> */
    private static function exampleParams(NotificationEvent $event): array
    {
        return collect($event->exposed_variables ?? [])->mapWithKeys(fn (array $variable) => [$variable['name'] => $variable['example']])->all();
    }

    /**
     * M2: al restaurar, el texto de una versión anterior a la regla también
     * debe ser texto plano sin enlaces (422 por campo, como en el `PUT`).
     *
     * @param  array<string, string>  $texts
     */
    private static function assertPlainText(array $texts): void
    {
        $errors = array_filter(array_map(fn (string $text) => InboxPlainText::violation($text), $texts));

        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn (string $message) => [$message], $errors));
        }
    }
}
