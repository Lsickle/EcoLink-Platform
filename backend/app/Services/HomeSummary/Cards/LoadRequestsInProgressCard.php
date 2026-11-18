<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\ServiceStatus;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T026, US4, aclaraciones 5 y 15): "Cargues en curso" del
 * Generador = sus solicitudes de cargue (`organization_id` = tenant) sin
 * estado final, con desglose por estado y los Borradores aparte. Igual que
 * `GET service-requests?status=in_progress&own=1` (SC-002). Como en el
 * listado del Generador (spec 011), INTERMEDIARY_APPROVED se muestra como
 * En Revisión.
 */
final class LoadRequestsInProgressCard extends HomeSummaryCard
{
    /** Orden del desglose; DRAFT al final ("Borradores", aclaración 5). */
    private const ORDER = ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED', 'SCHEDULED', 'IN_EXECUTION', 'DRAFT'];

    public function key(): string
    {
        return 'load_requests_in_progress';
    }

    public function module(): string
    {
        return 'SERVICIOS';
    }

    public function label(): string
    {
        return 'Cargues en curso';
    }

    public function permissions(): array
    {
        return ['service_requests.read'];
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
        // Agrupado por la FK, sin join: el alcance usa columnas sin calificar
        // (`organization_id`) que también existen en `service_statuses`.
        $byStatusId = WasteServiceRequest::query()
            ->visibleTo($user)
            ->ownedBy((int) $user->tenant_organization_id)
            ->inProgress()
            ->toBase()
            ->selectRaw('service_status_id, count(*) as total')
            ->groupBy('service_status_id')
            ->pluck('total', 'service_status_id');
        // Hallazgo #2 (T033): código y etiqueta de los estados REALES de las
        // solicitudes (nunca el estado propio de otra organización con el mismo código).
        $statuses = ServiceStatus::query()->whereKey($byStatusId->keys())->orderBy('id')->get(['id', 'code', 'name']);

        $totals = [];
        $labels = [];
        foreach ($statuses as $status) {
            $totals[$status->code] = ($totals[$status->code] ?? 0) + (int) $byStatusId[$status->id];
            $labels[$status->code] ??= (string) $status->name;
        }
        // Lo que el Generador ve como En Revisión (spec 011) toma el nombre del
        // estado global si ninguna de sus solicitudes está en UNDER_REVIEW.
        if (isset($labels['INTERMEDIARY_APPROVED']) && ! isset($labels['UNDER_REVIEW'])) {
            $labels['UNDER_REVIEW'] = (string) (ServiceStatus::query()->whereNull('organization_id')->where('code', 'UNDER_REVIEW')->value('name') ?? 'En Revisión');
        }

        $totals['UNDER_REVIEW'] = ($totals['UNDER_REVIEW'] ?? 0) + ($totals['INTERMEDIARY_APPROVED'] ?? 0);
        unset($totals['INTERMEDIARY_APPROVED']);

        // Estados conocidos en su orden; los propios de una organización, antes de los Borradores.
        $others = array_values(array_diff(array_keys($totals), self::ORDER));
        $codes = array_values(array_filter([...array_slice(self::ORDER, 0, -1), ...$others, 'DRAFT'], fn (string $code) => isset($totals[$code])));

        $breakdown = array_map(fn (string $code) => [
            'key' => $code,
            'label' => $code === 'DRAFT' ? 'Borradores' : (string) ($labels[$code] ?? $code),
            'count' => $totals[$code],
        ], $codes);

        return ['count' => array_sum($totals), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        return '/admin/service-requests?status=in_progress&own=1';
    }
}
