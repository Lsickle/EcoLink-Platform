<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;
use App\Services\ReceptionCalendarBranches;
use Illuminate\Support\Carbon;

/**
 * Spec 017 (T024/T024a, US3-2, FR-006, aclaraciones 16-17): "Citas de recepción
 * de hoy" = citas Programadas (activas, de solicitudes Aprobadas o Recibidas) en TODAS las plantas de la organización que se cruzan con el día
 * de hoy en su zona horaria. Mismo criterio que el calendario por planta
 * (`GET plant-reception-schedules`, `visibleTo`, solapamiento con
 * `start_from`/`start_to`), sumado sobre las plantas.
 */
final class ReceptionsTodayCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'receptions_today';
    }

    public function module(): string
    {
        return 'SERVICIOS';
    }

    public function label(): string
    {
        return 'Citas de recepción de hoy';
    }

    public function permissions(): array
    {
        return ['plant_reception_schedules.read'];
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
        return $this->measure($user, $today)['count'];
    }

    public function breakdown(User $user, string $today): array
    {
        return $this->measure($user, $today)['breakdown'];
    }

    public function measure(User $user, string $today): array
    {
        $byPlant = $this->countsByPlant($user, $today);

        return [
            'count' => array_sum(array_column($byPlant, 'count')),
            'breakdown' => array_map(fn (array $plant) => ['key' => (string) $plant['id'], 'label' => $plant['name'], 'count' => $plant['count']], $byPlant),
        ];
    }

    /**
     * Aclaración 16: la planta con citas hoy (la primera en el orden del
     * calendario si hay varias); sin citas, la primera planta.
     */
    public function href(User $user, string $today): string
    {
        $byPlant = $this->countsByPlant($user, $today);
        $target = collect($byPlant)->first(fn (array $plant) => $plant['count'] > 0) ?? ($byPlant[0] ?? null);

        return '/admin/unload-requests/agenda?date='.$today.($target === null ? '' : '&branch='.$target['id']);
    }

    /**
     * Citas Programadas de hoy por planta propia (aclaración 17: sin
     * Borradores), en el orden del selector del calendario
     * (`PlantReceptionScheduleController@branches`: sedes propias activas por
     * nombre). Mismo criterio que `GET plant-reception-schedules?status=SCHEDULED`
     * con `start_from`/`start_to` del día.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    private function countsByPlant(User $user, string $today): array
    {
        // Hallazgo #6 (T033): `measure()` y `href()` comparten la consulta.
        return $this->memo[$user->id.'|'.$today] ??= $this->queryCountsByPlant($user, $today);
    }

    /** @var array<string, list<array{id: int, name: string, count: int}>> */
    private array $memo = [];

    /** @return list<array{id: int, name: string, count: int}> */
    private function queryCountsByPlant(User $user, string $today): array
    {
        $timezone = $user->tenantOrganization?->timezone ?: Organization::DEFAULT_TIMEZONE;
        $dayStart = Carbon::parse($today, $timezone)->startOfDay();

        // Aclaración 23: lo que el usuario ve en el calendario (`visibleTo`),
        // también en plantas de otros donde su organización es destinataria o
        // transportadora.
        $totals = PlantReceptionSchedule::query()
            ->ofAgendaRequests()
            ->where('is_active', true)
            ->where('status', PlantReceptionSchedule::STATUS_SCHEDULED)
            ->visibleTo($user)
            ->where('scheduled_end_at', '>', $dayStart->copy()->utc())
            ->where('scheduled_start_at', '<', $dayStart->copy()->addDay()->utc())
            ->toBase()
            ->selectRaw('receiving_branch_id, count(*) as total')
            ->groupBy('receiving_branch_id')
            ->pluck('total', 'receiving_branch_id');

        // Solo las plantas que el selector del calendario le ofrece, en su orden.
        return ReceptionCalendarBranches::forTenant((int) $user->tenant_organization_id, isStaff: false)
            ->map(fn (object $branch) => ['id' => (int) $branch->id, 'name' => (string) $branch->name, 'count' => (int) ($totals[$branch->id] ?? 0)])
            ->values()
            ->all();
    }
}
