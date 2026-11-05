<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\Api\AuthController;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * RN-038: todo cambio de permisos/roles/usuarios administrativo debe quedar
 * registrado. Mismo patrón de {@see AuthController::logSecurityEvent()},
 * extraído a un trait para reutilizarse entre los controladores Admin/*
 * sin duplicar código ni tocar AuthController (fuera de alcance de este
 * lote).
 */
trait LogsSecurityEvents
{
    private function logSecurityEvent(
        Request $request,
        string $eventType,
        string $result,
        string $description,
        ?User $actor = null,
        ?array $metadata = null,
    ): void {
        SecurityLog::query()->create($this->securityLogAttributes($request, $eventType, $result, $description, $actor, $metadata));
    }

    /**
     * Varios eventos del mismo tipo y actor en UN solo INSERT (spec 005,
     * revisión de código: la carga masiva registra una exclusión por sede y
     * por fila). Mismos campos que `logSecurityEvent()` -- salen de
     * `securityLogAttributes()` --, más `uuid` y `occurred_at`, que en el
     * camino de un solo evento rellenan `HasUuid` y `SecurityLog::booted()`.
     * Al no pasar por Eloquent no dispara eventos de modelo; hoy
     * `SecurityLog` no tiene observers.
     *
     * @param  list<array{description: string, metadata: array<string, mixed>|null}>  $entries
     */
    private function logSecurityEventsInBatch(Request $request, string $eventType, string $result, ?User $actor, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $occurredAt = now();

        SecurityLog::query()->insert(array_map(fn (array $entry) => [
            ...$this->securityLogAttributes($request, $eventType, $result, $entry['description'], $actor, null),
            'metadata' => $entry['metadata'] === null ? null : json_encode($entry['metadata']),
            'uuid' => (string) Str::uuid(),
            'occurred_at' => $occurredAt,
        ], $entries));
    }

    /**
     * @return array<string, mixed>
     */
    private function securityLogAttributes(
        Request $request,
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
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'metadata' => $metadata,
            'risk_level' => $result === 'FAILURE' ? 'MEDIUM' : 'LOW',
        ];
    }
}
