<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\UnloadReception;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T023, US3-1, FR-006): "Recepciones por registrar" = recepciones
 * declaradas ("Por pesar") en las plantas de la organización, modo PLATFORM,
 * con el alcance del lado planta de `GET unload-receptions`
 * (`UnloadReception::scopeVisibleToPlant`) y `status=DECLARED`.
 */
final class ReceptionsToRegisterCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'receptions_to_register';
    }

    public function module(): string
    {
        return 'OPERACIONES';
    }

    public function label(): string
    {
        return 'Recepciones por registrar';
    }

    public function permissions(): array
    {
        return ['unload_receptions.weigh'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    public function count(User $user, string $today): int
    {
        return UnloadReception::query()->visibleToPlant($user)->where('status', UnloadReception::STATUS_DECLARED)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/unload-receptions?status='.UnloadReception::STATUS_DECLARED;
    }
}
