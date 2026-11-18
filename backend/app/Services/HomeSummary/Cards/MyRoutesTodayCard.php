<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T028 y T037a, US5, aclaración 27): "Mis recorridos" = recorridos
 * donde la ficha ligada del usuario (`CollectionRoutePolicy::assignablePersonnel`)
 * es el conductor o el auxiliar vigente -- la ventana de `crewWindowRoutes`
 * sin la tripulación pasada --: los de hoy en Confirmado o En ruta más los que
 * siguen En ruta de días anteriores. Con exactamente un recorrido En ruta (de
 * cualquier día) enlaza a ese recorrido; si no, a Mis recorridos. La `key` se
 * conserva (`my_routes_today`) para no romper el catálogo del frontend.
 */
final class MyRoutesTodayCard extends HomeSummaryCard
{
    private const TODAY_STATUSES = ['CONF', 'EJEC'];

    public function key(): string
    {
        return 'my_routes_today';
    }

    public function module(): string
    {
        return 'LOGISTICA';
    }

    public function label(): string
    {
        return 'Mis recorridos';
    }

    public function permissions(): array
    {
        return ['transport_routes.read_assigned'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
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
        $routes = $this->assignedRoutes($user, $today);
        $todayCount = count(array_filter($routes, fn (array $route) => $route['date'] === $today));

        $breakdown = [
            ['key' => 'today', 'label' => 'De hoy', 'count' => $todayCount],
            ['key' => 'previous_in_progress', 'label' => 'En ruta de días anteriores', 'count' => count($routes) - $todayCount],
        ];

        return ['count' => count($routes), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        $onRoute = array_values(array_filter($this->assignedRoutes($user, $today), fn (array $route) => $route['code'] === 'EJEC'));

        return count($onRoute) === 1 ? '/admin/collection-routes/'.$onRoute[0]['id'] : '/admin/my-routes';
    }

    /**
     * Hallazgo #6 (T033): `measure()` y `href()` comparten la consulta.
     *
     * @return list<array{id: int, code: string, date: string}>
     */
    private function assignedRoutes(User $user, string $today): array
    {
        return $this->memo[$user->id.'|'.$today] ??= $this->queryAssignedRoutes($user, $today);
    }

    /** @var array<string, list<array{id: int, code: string, date: string}>> */
    private array $memo = [];

    /** @return list<array{id: int, code: string, date: string}> */
    private function queryAssignedRoutes(User $user, string $today): array
    {
        $personnel = CollectionRoutePolicy::assignablePersonnel($user);

        if ($personnel === null) {
            return [];
        }

        return CollectionRoutePolicy::crewWindowRoutes((int) $personnel->organization_id)
            ->where(fn ($query) => $query
                ->where('transport_personnel_id', $personnel->id)
                ->orWhere('assistant_personnel_id', $personnel->id))
            ->join('transport_statuses', 'transport_statuses.id', '=', 'transport_routes.transport_status_id')
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereDate('route_date', $today)->whereIn('transport_statuses.code', self::TODAY_STATUSES))
                ->orWhere(fn ($query) => $query->whereDate('route_date', '<', $today)->where('transport_statuses.code', 'EJEC')))
            ->get(['transport_routes.id', 'transport_routes.route_date', 'transport_statuses.code'])
            ->map(fn ($route) => ['id' => (int) $route->id, 'code' => (string) $route->code, 'date' => $route->route_date->toDateString()])
            ->all();
    }
}
