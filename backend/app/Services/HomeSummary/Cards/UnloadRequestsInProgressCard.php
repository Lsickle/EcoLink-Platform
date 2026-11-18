<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T026, US4, aclaraciones 5, 9, 14 y 15): "Descargues en curso"
 * del Generador = sus solicitudes de descargue de autotransporte
 * (`UnloadRequest::scopeOwnedBy`) sin estado final -- APPROVED cuenta hasta
 * que la planta reciba --, con desglose por estado y los Borradores aparte.
 * Igual que `GET unload-requests?status=in_progress&own=1` (SC-002).
 */
final class UnloadRequestsInProgressCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'unload_requests_in_progress';
    }

    public function module(): string
    {
        return 'SERVICIOS';
    }

    public function label(): string
    {
        return 'Descargues en curso';
    }

    public function permissions(): array
    {
        return ['unload_requests.read'];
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
        return $this->measure($user, $today)['count'];
    }

    public function breakdown(User $user, string $today): array
    {
        return $this->measure($user, $today)['breakdown'];
    }

    public function measure(User $user, string $today): array
    {
        // Agrupado por la FK, sin join (el alcance usa columnas sin calificar).
        $byStatusId = UnloadRequest::query()
            ->accessibleBy($user)
            ->ownedBy((int) $user->tenant_organization_id)
            ->inProgress()
            ->toBase()
            ->selectRaw('unload_request_status_id, count(*) as total')
            ->groupBy('unload_request_status_id')
            ->pluck('total', 'unload_request_status_id');

        $rows = UnloadRequestStatus::query()->whereKey($byStatusId->keys())->get(['id', 'code', 'name', 'sort_order'])
            ->groupBy('code')
            ->map(fn ($statuses, string $code) => (object) [
                'code' => $code,
                'name' => (string) $statuses->first()->name,
                'sort_order' => (int) $statuses->min('sort_order'),
                'total' => $statuses->sum(fn (UnloadRequestStatus $status) => (int) $byStatusId[$status->id]),
            ])
            // Los Borradores, aparte y al final (aclaración 5).
            ->sortBy(fn (object $row) => [$row->code === 'DRAFT' ? 1 : 0, $row->sort_order])
            ->values();

        $breakdown = $rows->map(fn (object $row) => [
            'key' => (string) $row->code,
            'label' => $row->code === 'DRAFT' ? 'Borradores' : $row->name,
            'count' => (int) $row->total,
        ])->all();

        return ['count' => array_sum(array_column($breakdown, 'count')), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        return '/admin/unload-requests?status=in_progress&own=1';
    }
}
