<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\UnloadRequest;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T021, US2-2, FR-006): solicitudes de descargue en el paso que le toca a
 * la organización del usuario (en la cadena, primero el Subgestor, spec 009),
 * sobre `accessibleBy`, igual que `GET unload-requests?awaiting=me` (SC-002).
 */
final class UnloadRequestsAwaitingCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'unload_requests_awaiting';
    }

    public function module(): string
    {
        return 'SERVICIOS';
    }

    public function label(): string
    {
        return 'Solicitudes de descargue por aprobar';
    }

    public function permissions(): array
    {
        return ['unload_requests.read'];
    }

    /** Solo quien puede decidir (spec 017, aclaración 18). */
    public function requiredPermissions(): array
    {
        return ['unload_requests.decide'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    public function businessRoles(): ?array
    {
        return ['GESTOR', 'SUBGESTOR'];
    }

    public function count(User $user, string $today): int
    {
        return UnloadRequest::query()->accessibleBy($user)->awaitingDecisionBy($user->tenantOrganization)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/unload-requests?awaiting=me';
    }
}
