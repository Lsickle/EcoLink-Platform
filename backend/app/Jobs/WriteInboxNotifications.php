<?php

namespace App\Jobs;

use App\Services\SecurityEventLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 022 (research R3; FR-003, FR-004, SC-005): escribe las notificaciones
 * de un evento para todos sus destinatarios en un INSERT en lote con
 * `ON CONFLICT (event_key, user_id) DO NOTHING`: reintentar el job (o recibir
 * dos veces el mismo evento) deja una sola fila por usuario.
 *
 *   - Lo despacha `InboxNotifier` con el mensaje ya renderizado; va después
 *     del commit (si la acción se revierte, no sale) en la cola `default`.
 *   - 3 intentos. Si se agotan, `failed()` registra `INBOX_DELIVERY_FAILED`
 *     sin el texto ni el mensaje de la excepción (pueden traer datos).
 */
class WriteInboxNotifications implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    private const CHUNK = 500;

    /**
     * @param  list<array{user_id: int, tenant_organization_id: int}>  $recipients
     */
    public function __construct(
        public readonly int $notificationEventId,
        public readonly string $eventCode,
        public readonly string $eventKey,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $entityType,
        public readonly ?string $entityUuid,
        public readonly ?string $href,
        public readonly ?string $permissionCode,
        public readonly array $recipients,
    ) {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function handle(): void
    {
        // Un usuario borrado entre el evento y el job rompería la FK del lote entero.
        $existing = DB::table('users')
            ->whereIn('id', array_column($this->recipients, 'user_id'))
            ->pluck('id')
            ->flip();
        $recipients = array_values(array_filter($this->recipients, fn (array $recipient) => $existing->has($recipient['user_id'])));
        $now = now();

        foreach (array_chunk($recipients, self::CHUNK) as $chunk) {
            $values = [];
            $bindings = [];

            foreach ($chunk as $recipient) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $bindings,
                    (string) Str::uuid(), $recipient['user_id'], $recipient['tenant_organization_id'], $this->notificationEventId,
                    $this->permissionCode, $this->eventKey, $this->title, $this->body, $this->entityType, $this->entityUuid, $this->href, $now,
                );
            }

            // En su propia transacción: si falla, no deja abortada una transacción externa.
            DB::transaction(fn () => DB::insert(
                'INSERT INTO inbox_notifications (uuid, user_id, tenant_organization_id, notification_event_id, permission_code, event_key, title, body, entity_type, entity_uuid, href, created_at) VALUES '
                .implode(', ', $values)
                .' ON CONFLICT (event_key, user_id) DO NOTHING',
                $bindings,
            ));
        }
    }

    public function failed(?Throwable $exception): void
    {
        SecurityEventLogger::log([], 'INBOX_DELIVERY_FAILED', 'FAILURE', 'No se pudieron crear las notificaciones de la bandeja de un aviso.', null, [
            'event_code' => $this->eventCode,
            'recipient_count' => count($this->recipients),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
