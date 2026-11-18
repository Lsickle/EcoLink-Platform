<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\WasteServiceRequest;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T021, US2-1, FR-006): solicitudes de cargue cuyo decisor pendiente es la
 * organización del usuario, sobre el alcance del listado (`visibleTo`), igual
 * que `GET service-requests?awaiting=me` (SC-002).
 */
final class LoadRequestsAwaitingCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'load_requests_awaiting';
    }

    public function module(): string
    {
        return 'SERVICIOS';
    }

    public function label(): string
    {
        return 'Solicitudes de cargue por aprobar';
    }

    public function permissions(): array
    {
        return ['service_requests.read'];
    }

    /** Solo quien puede decidir (spec 017, aclaración 18). */
    public function requiredPermissions(): array
    {
        return ['service_requests.evaluate'];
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
        return WasteServiceRequest::query()->visibleTo($user)->awaitingDecisionBy($user->tenantOrganization)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/service-requests?awaiting=me';
    }
}
