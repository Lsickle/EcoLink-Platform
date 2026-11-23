<?php

use App\Models\Conciliation;
use App\Models\TransportRoute;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Services\HomeSummary\Cards\ConciliationsPendingCard;
use Database\Factories\ConciliationFactory;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConciliationScenario;

// Spec 019 (US2, T022; research R9, FR-023, US2-4): tarjeta "Conciliaciones
// de peso" del Inicio = conciliaciones que esperan respuesta de mi
// organización + grupos por conciliar, sin ventana de días, para los dos
// lados. Mismos alcances que la bandeja (`ConciliationInboxQuery`).

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
    $this->seed(SidebarModuleSeeder::class);
    foreach ([$this->c->carrier, $this->c->receiver, $this->c->stranger] as $organization) {
        $organization->enableAllSidebarModulesByDefault();
    }
});

function cpcGroup(ConciliationScenario $c, array $reception = []): UnloadReceptionGroup
{
    $route = TransportRoute::factory()->trip('FIN')->create(['organization_id' => $c->carrier->id]);

    return ConciliationFactory::outOfToleranceGroup(
        ['transport_route_id' => $route->id, 'tenant_organization_id' => $c->carrier->id, 'receiving_branch_id' => $c->plant->id, 'receiving_organization_id' => $c->receiver->id, ...$reception],
        ['gestor_organization_id' => $c->receiver->id],
    );
}

function cpcAwaiting(ConciliationScenario $c, int $awaitingOrganizationId): Conciliation
{
    return Conciliation::factory()->create(['unload_reception_group_id' => cpcGroup($c)->id, 'awaiting_organization_id' => $awaitingOrganizationId]);
}

/** @return array<string, mixed>|null */
function cpcCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'conciliations_pending');
}

test('spec 019 T022 R9 FR-023: espera mi respuesta + por conciliar, cada contador con el enlace a su pestaña, para los dos lados, sin ventana de días', function () {
    $c = $this->c;
    cpcGroup($c, ['weighed_at' => now()->subDays(200)]);
    cpcAwaiting($c, $c->receiver->id);
    cpcAwaiting($c, $c->receiver->id);
    cpcAwaiting($c, $c->carrier->id);
    $c->conciliation(cpcGroup($c), agreed: '95.000');

    expect(cpcCard($this, $c->receiverLogistics))->toBe([
        'key' => 'conciliations_pending',
        'module' => 'CERTIFICADOS',
        'label' => 'Conciliaciones de peso',
        'status' => 'ok',
        'count' => 4,
        'breakdown' => [
            ['key' => 'awaiting_me', 'label' => 'Esperan tu respuesta', 'count' => 2, 'href' => '/admin/conciliations?tab=awaiting_me'],
            ['key' => 'to_conciliate', 'label' => 'Por conciliar', 'count' => 2, 'href' => '/admin/conciliations?tab=to_conciliate'],
        ],
        'href' => '/admin/conciliations?tab=awaiting_me',
    ])->and(cpcCard($this, $c->carrierOperations))->toMatchArray([
        'count' => 3,
        'breakdown' => [
            ['key' => 'awaiting_me', 'label' => 'Esperan tu respuesta', 'count' => 1, 'href' => '/admin/conciliations?tab=awaiting_me'],
            ['key' => 'to_conciliate', 'label' => 'Por conciliar', 'count' => 2, 'href' => '/admin/conciliations?tab=to_conciliate'],
        ],
    ]);
});

test('spec 019 T022 SC-002: los números coinciden con los totales de la bandeja', function () {
    $c = $this->c;
    cpcAwaiting($c, $c->carrier->id);

    $card = collect(cpcCard($this, $c->carrierLogistics)['breakdown'])->pluck('count', 'key');

    foreach (['awaiting_me', 'to_conciliate'] as $tab) {
        expect($card[$tab])->toBe($this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab='.$tab)->assertOk()->json('meta.total'));
    }
});

test('spec 019 T022 R9: sin nada esperando, enlaza a por conciliar', function () {
    $c = $this->c;
    cpcAwaiting($c, $c->receiver->id);

    expect(cpcCard($this, $c->carrierLogistics))->toMatchArray([
        'count' => 1,
        'breakdown' => [['key' => 'to_conciliate', 'label' => 'Por conciliar', 'count' => 1, 'href' => '/admin/conciliations?tab=to_conciliate']],
        'href' => '/admin/conciliations?tab=to_conciliate',
    ]);
});

test('spec 019 T022 FR-016: lo de otras organizaciones no cuenta', function () {
    $c = $this->c;
    cpcAwaiting($c, $c->receiver->id);

    expect(cpcCard($this, $c->strangerLogistics))->toMatchArray(['count' => 0, 'breakdown' => []]);
});

test('spec 019 T022 R9: oculta sin conciliations.read, y el staff no la recibe (audiencia tenant)', function () {
    expect(cpcCard($this, $this->c->carrierDriver))->toBeNull()
        ->and(cpcCard($this, $this->c->staff))->toBeNull();
});

test('spec 019 R9 (revisión de código, hallazgo 6): count, breakdown y href se calculan con una sola medición por construcción', function () {
    cpcAwaiting($this->c, $this->c->carrier->id);
    cpcGroup($this->c);
    $user = $this->c->carrierLogistics;
    $today = now()->toDateString();

    $queriesOf = function (callable $build): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $build();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $user->rememberingPermissions(function () use ($user, $today, $queriesOf) {
        // Calienta el memo de permisos: solo se comparan las consultas de la medición.
        (new ConciliationsPendingCard)->measure($user, $today);
        $measureOnly = $queriesOf(fn () => (new ConciliationsPendingCard)->measure($user, $today));
        $card = new ConciliationsPendingCard;
        $all = $queriesOf(function () use ($card, $user, $today) {
            $measure = $card->measure($user, $today);
            expect($measure['count'])->toBe(3)
                ->and($card->count($user, $today))->toBe(3)
                ->and($card->breakdown($user, $today))->toBe($measure['breakdown'])
                ->and($card->href($user, $today))->toBe('/admin/conciliations?tab=awaiting_me');
        });

        expect($all)->toBe($measureOnly);
    });
});
