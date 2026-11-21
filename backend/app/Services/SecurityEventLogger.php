<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * RN-038 / spec 001 (research R6, FR-007): registro de eventos de seguridad a
 * partir de un contexto `{ip, user_agent}` en vez de un `Request`. Lo usa el
 * trait {@see LogsSecurityEvents} (con el contexto de la petición, sin cambio
 * de comportamiento) y el job de la carga masiva (con el contexto guardado al
 * subir el archivo, porque en la cola no hay petición).
 *
 * @phpstan-type SecurityContext array{ip?: string|null, user_agent?: string|null}
 */
class SecurityEventLogger
{
    /**
     * @return array{ip: string|null, user_agent: string|null}
     */
    public static function contextFromRequest(Request $request): array
    {
        return ['ip' => $request->ip(), 'user_agent' => $request->userAgent()];
    }

    /**
     * @param  SecurityContext  $context
     * @param  array<string, mixed>|null  $metadata
     */
    public static function log(
        array $context,
        string $eventType,
        string $result,
        string $description,
        ?User $actor = null,
        ?array $metadata = null,
    ): void {
        SecurityLog::query()->create(self::attributes($context, $eventType, $result, $description, $actor, $metadata));
    }

    /**
     * Varios eventos del mismo tipo y actor en UN solo INSERT (spec 005,
     * revisión de código). Mismos campos que `log()`, más `uuid` y
     * `occurred_at`, que en el camino de un solo evento rellenan `HasUuid` y
     * `SecurityLog::booted()`. Al no pasar por Eloquent no dispara eventos de
     * modelo; hoy `SecurityLog` no tiene observers.
     *
     * @param  SecurityContext  $context
     * @param  list<array{description: string, metadata: array<string, mixed>|null}>  $entries
     */
    public static function logBatch(array $context, string $eventType, string $result, ?User $actor, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $occurredAt = now();

        SecurityLog::query()->insert(array_map(fn (array $entry) => [
            ...self::attributes($context, $eventType, $result, $entry['description'], $actor, null),
            'metadata' => $entry['metadata'] === null ? null : json_encode($entry['metadata']),
            'uuid' => (string) Str::uuid(),
            'occurred_at' => $occurredAt,
        ], $entries));
    }

    /**
     * @param  SecurityContext  $context
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>
     */
    public static function attributes(
        array $context,
        string $eventType,
        string $result,
        string $description,
        ?User $actor,
        ?array $metadata,
    ): array {
        return [
            'tenant_organization_id' => $actor?->tenant_organization_id,
            'user_id' => $actor?->id,
            'person_id' => $actor?->person_id,
            'event_type' => $eventType,
            'result' => $result,
            'description' => $description,
            'ip_address' => $context['ip'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'metadata' => $metadata,
            'risk_level' => $result === 'FAILURE' ? 'MEDIUM' : 'LOW',
        ];
    }
}
