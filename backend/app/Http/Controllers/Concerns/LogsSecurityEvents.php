<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\Api\AuthController;
use App\Models\User;
use App\Services\SecurityEventLogger;
use Illuminate\Http\Request;

/**
 * RN-038: todo cambio de permisos/roles/usuarios administrativo debe quedar
 * registrado. Mismo patrón de {@see AuthController::logSecurityEvent()},
 * extraído a un trait para reutilizarse entre los controladores Admin/*
 * sin duplicar código ni tocar AuthController (fuera de alcance de este
 * lote).
 *
 * Spec 001 (research R6): la lógica vive en {@see SecurityEventLogger}, que
 * también usa el job de la carga masiva con el contexto guardado; este trait
 * solo le pasa el contexto de la petición, sin cambio de comportamiento.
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
        SecurityEventLogger::log(SecurityEventLogger::contextFromRequest($request), $eventType, $result, $description, $actor, $metadata);
    }

    /**
     * Varios eventos del mismo tipo y actor en UN solo INSERT (spec 005,
     * revisión de código: la carga masiva registra una exclusión por sede y
     * por fila). Ver {@see SecurityEventLogger::logBatch()}.
     *
     * @param  list<array{description: string, metadata: array<string, mixed>|null}>  $entries
     */
    private function logSecurityEventsInBatch(Request $request, string $eventType, string $result, ?User $actor, array $entries): void
    {
        SecurityEventLogger::logBatch(SecurityEventLogger::contextFromRequest($request), $eventType, $result, $actor, $entries);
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
        return SecurityEventLogger::attributes(SecurityEventLogger::contextFromRequest($request), $eventType, $result, $description, $actor, $metadata);
    }
}
