<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\ConciliationInboxQuery;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 019 (T024, research R9, FR-023, US2-4): "Conciliaciones de peso" =
 * conciliaciones que esperan respuesta de mi organización + grupos fuera de
 * tolerancia por conciliar, sin ventana de días y para los dos lados
 * (transportador y receptora). Mismos alcances que `GET conciliations?tab=
 * awaiting_me` y `?tab=to_conciliate` (`ConciliationInboxQuery`, SC-002 de la
 * spec 017). La tarjeta enlaza a `awaiting_me`, o a `to_conciliate` si nada
 * espera; FR-023: cada contador del desglose enlaza a su pestaña (`href`).
 */
final class ConciliationsPendingCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'conciliations_pending';
    }

    public function module(): string
    {
        return 'CERTIFICADOS';
    }

    public function label(): string
    {
        return 'Conciliaciones de peso';
    }

    public function permissions(): array
    {
        return ['conciliations.read'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    /**
     * Revisión de código (hallazgo 6): los dos conteos se miden una vez por
     * construcción (la tarjeta se instancia en cada armado del resumen) y se
     * reutilizan en `count`, `breakdown`, `measure` y `href`.
     *
     * @var array{user_id: int, awaiting_me: int, to_conciliate: int}|null
     */
    private ?array $counts = null;

    public function count(User $user, string $today): int
    {
        return $this->measure($user, $today)['count'];
    }

    public function breakdown(User $user, string $today): array
    {
        $counts = $this->counts($user);

        return [
            ['key' => 'awaiting_me', 'label' => 'Esperan tu respuesta', 'count' => $counts['awaiting_me'], 'href' => self::tabHref(ConciliationInboxQuery::TAB_AWAITING_ME)],
            ['key' => 'to_conciliate', 'label' => 'Por conciliar', 'count' => $counts['to_conciliate'], 'href' => self::tabHref(ConciliationInboxQuery::TAB_TO_CONCILIATE)],
        ];
    }

    public function measure(User $user, string $today): array
    {
        $breakdown = $this->breakdown($user, $today);

        return ['count' => array_sum(array_column($breakdown, 'count')), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        $tab = $this->counts($user)['awaiting_me'] > 0 ? ConciliationInboxQuery::TAB_AWAITING_ME : ConciliationInboxQuery::TAB_TO_CONCILIATE;

        return self::tabHref($tab);
    }

    private static function tabHref(string $tab): string
    {
        return '/admin/conciliations?tab='.$tab;
    }

    /** @return array{user_id: int, awaiting_me: int, to_conciliate: int} */
    private function counts(User $user): array
    {
        if ($this->counts === null || $this->counts['user_id'] !== $user->id) {
            $this->counts = [
                'user_id' => $user->id,
                'awaiting_me' => ConciliationInboxQuery::conciliations($user, ConciliationInboxQuery::TAB_AWAITING_ME)->count(),
                'to_conciliate' => ConciliationInboxQuery::toConciliate($user)->count(),
            ];
        }

        return $this->counts;
    }
}
