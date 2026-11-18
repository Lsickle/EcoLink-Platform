<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\WasteTreatmentApproval;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T021, US2-3, FR-006): evaluaciones que esperan la respuesta técnica de la
 * organización del usuario (Gestor evaluador o Subgestor después del Gestor),
 * igual que `GET treatment-approvals?awaiting=me` (SC-002). Son siempre filas
 * del lado evaluador, que el listado ya muestra.
 */
final class EvaluationsAwaitingCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'evaluations_awaiting';
    }

    public function module(): string
    {
        return 'RESIDUOS';
    }

    public function label(): string
    {
        return 'Evaluaciones por responder';
    }

    public function permissions(): array
    {
        return ['treatment_approvals.read'];
    }

    /** Solo quien puede decidir (spec 017, aclaración 18). */
    public function requiredPermissions(): array
    {
        return ['treatment_approvals.evaluate'];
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
        return WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($user->tenantOrganization)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/treatment-approvals?awaiting=me';
    }
}
