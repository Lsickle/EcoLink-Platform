<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Models\WasteTreatmentApproval;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T027, US4, FR-006): "Evaluaciones en espera" del Generador =
 * evaluaciones de sus residuos que ve como dueño
 * (`WasteTreatmentApproval::scopeOwnedOnlyBy`) con el estado técnico que él ve
 * pendiente (`ownerTechnicalStatusCode('PENDING')`, spec 008 R6). Igual que
 * `GET treatment-approvals?technical_status=PENDING&perspective=owner` (SC-002).
 */
final class EvaluationsWaitingCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'evaluations_waiting';
    }

    public function module(): string
    {
        return 'RESIDUOS';
    }

    public function label(): string
    {
        return 'Evaluaciones en espera';
    }

    public function permissions(): array
    {
        return ['treatment_approvals.read'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    public function businessRoles(): ?array
    {
        return ['GENERATOR'];
    }

    public function count(User $user, string $today): int
    {
        return WasteTreatmentApproval::query()
            ->ownedOnlyBy((int) $user->tenant_organization_id)
            ->ownerTechnicalStatusCode('PENDING')
            ->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/treatment-approvals?technical_status=PENDING&perspective=owner';
    }
}
