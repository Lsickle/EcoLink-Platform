<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\InvitationRequest;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T030, FR-015, aclaración 7): "Solicitudes de invitación" sin
 * revisar (PENDING), solo personal de EcoLink con `users.create`, como
 * `InvitationRequestController@index`. La vista filtra PENDING por defecto.
 */
final class InvitationRequestsCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'invitation_requests';
    }

    public function module(): string
    {
        return self::MODULE_PLATFORM;
    }

    public function label(): string
    {
        return 'Solicitudes de invitación';
    }

    public function permissions(): array
    {
        return ['users.create'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_STAFF;
    }

    public function count(User $user, string $today): int
    {
        return InvitationRequest::query()->where('status', 'PENDING')->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/invitation-requests';
    }
}
