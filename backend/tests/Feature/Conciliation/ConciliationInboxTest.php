<?php

use App\Models\Branch;
use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Database\Factories\ConciliationFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ConciliationScenario;

// Spec 019 (US2, T021; contracts §1, §1b y §2, FR-016, FR-020): bandeja de
// conciliación de pesos, opciones de sus filtros y comparativo de un grupo
// sin conciliación.

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
});

/**
 * Grupo fuera de tolerancia de una recepción CLOSED de `$carrier` en `$plant`.
 *
 * @param  array<string, mixed>  $reception
 */
function citGroup(Organization $carrier, Branch $plant, array $reception = []): UnloadReceptionGroup
{
    $route = TransportRoute::factory()->trip('FIN')->create(['organization_id' => $carrier->id]);

    return ConciliationFactory::outOfToleranceGroup(
        ['transport_route_id' => $route->id, 'tenant_organization_id' => $carrier->id, 'receiving_branch_id' => $plant->id, 'receiving_organization_id' => $plant->organization_id, ...$reception],
        ['gestor_organization_id' => $plant->organization_id],
    );
}

/** Conciliación abierta del grupo con el turno en `$awaiting`. */
function citOpen(ConciliationScenario $c, UnloadReceptionGroup $group, Organization $awaiting): Conciliation
{
    return Conciliation::factory()->create([
        'unload_reception_group_id' => $group->id,
        'awaiting_organization_id' => $awaiting->id,
        'opened_by_user_id' => $c->carrierLogistics->id,
        'opened_by_organization_id' => $c->carrier->id,
    ])->fresh();
}

/** @return list<mixed> */
function citTab($test, User $user, string $tab, array $query = [], string $key = 'uuid'): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/conciliations?'.http_build_query(['tab' => $tab, ...$query]))->assertOk()->json('data'))
        ->pluck($key)->sort()->values()->all();
}

/** @param  iterable<Conciliation|UnloadReceptionGroup>  $models */
function citKeys(iterable $models, string $attribute = 'uuid'): array
{
    return collect($models)->pluck($attribute)->sort()->values()->all();
}

/**
 * A -> B: el grupo del escenario por conciliar, una abierta que espera a B,
 * una que espera a A y una acordada. C -> D: un grupo por conciliar y una
 * abierta, ajenos a A y B.
 *
 * @return array<string, mixed>
 */
function citFixture($test): array
{
    $c = $test->c;
    $awaitingReceiver = citOpen($c, citGroup($c->carrier, $c->plant), $c->receiver);
    $awaitingCarrier = citOpen($c, citGroup($c->carrier, $c->plant), $c->carrier);
    $agreed = $c->conciliation(citGroup($c->carrier, $c->plant), agreed: '95.000');

    $d = CollectionRouteScenario::organization('GESTOR');
    $dPlant = Branch::factory()->create(['organization_id' => $d->id, 'name' => 'Planta D']);
    $foreignGroup = citGroup($c->stranger, $dPlant);
    $foreignOpen = Conciliation::factory()->create(['unload_reception_group_id' => citGroup($c->stranger, $dPlant)->id])->fresh();

    return compact('awaitingReceiver', 'awaitingCarrier', 'agreed', 'd', 'dPlant', 'foreignGroup', 'foreignOpen');
}

test('spec 019 T021 FR-020: pestañas del tenant para los dos lados', function () {
    $f = citFixture($this);
    $c = $this->c;

    expect(citTab($this, $c->carrierLogistics, 'to_conciliate', key: 'group_id'))->toBe([$c->outOfToleranceGroup->id])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_me'))->toBe([$f['awaitingCarrier']->uuid])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_other'))->toBe([$f['awaitingReceiver']->uuid])
        ->and(citTab($this, $c->carrierLogistics, 'agreed'))->toBe([$f['agreed']->uuid])
        ->and(citTab($this, $c->receiverOperations, 'to_conciliate', key: 'group_id'))->toBe([$c->outOfToleranceGroup->id])
        ->and(citTab($this, $c->receiverOperations, 'awaiting_me'))->toBe([$f['awaitingReceiver']->uuid])
        ->and(citTab($this, $c->receiverOperations, 'awaiting_other'))->toBe([$f['awaitingCarrier']->uuid])
        ->and(citTab($this, $c->receiverOperations, 'agreed'))->toBe([$f['agreed']->uuid]);
});

test('spec 019 T021 FR-020: por conciliar excluye los grupos dentro de tolerancia, de recepciones sin cerrar y los que ya tienen conciliación', function () {
    $c = $this->c;
    $c->openReceptionGroup();
    citOpen($c, citGroup($c->carrier, $c->plant), $c->receiver);

    expect(citTab($this, $c->carrierAdmin, 'to_conciliate', key: 'group_id'))->toBe([$c->outOfToleranceGroup->id]);
});

test('spec 019 T021 FR-023: los grupos fuera de tolerancia antiguos siguen en por conciliar (sin ventana de días)', function () {
    $c = $this->c;
    $old = citGroup($c->carrier, $c->plant, ['weighed_at' => now()->subDays(400), 'declared_at' => now()->subDays(400), 'closed_at' => now()->subDays(400)]);

    expect(citTab($this, $c->carrierLogistics, 'to_conciliate', key: 'group_id'))->toBe(citKeys([$c->outOfToleranceGroup, $old], 'id'));
});

test('spec 019 T021 contracts §1: forma de una fila de por conciliar', function () {
    $c = $this->c;
    $group = $c->outOfToleranceGroup->load('reception.route', 'treatment');

    $row = $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertOk()->json('data.0');

    expect($row)->toBe([
        'group_id' => $group->id,
        'reception_uuid' => $group->reception->uuid,
        'route' => ['id' => $group->reception->route->id, 'code' => $group->reception->route->route_code],
        'weighed_at' => $group->reception->weighed_at->toIso8601ZuluString(),
        'receiving_branch' => ['id' => $c->plant->id, 'name' => 'Planta B'],
        'treatment' => ['id' => $group->treatment->id, 'name' => $group->treatment->name],
        'gestor' => ['id' => $c->receiver->id, 'name' => $c->receiver->legal_name],
        'carrier_organization' => ['id' => $c->carrier->id, 'name' => $c->carrier->legal_name],
        'receiving_organization' => ['id' => $c->receiver->id, 'name' => $c->receiver->legal_name],
        'mode' => 'BILATERAL',
        'loaded_weight_kg' => '100.000',
        'declared_unload_kg' => '100.000',
        'received_weight_kg' => '90.000',
        'discrepancy_kg' => '-10.000',
        'discrepancy_percentage' => '-10.00',
        'tolerance_percent' => '2.00',
        'can_open' => true,
        'can_register_single_party' => false,
    ]);
});

test('spec 019 T021 R4: can_open sigue a la policy open (staff y una sola parte no; la contraparte sí)', function () {
    $c = $this->c;
    $external = $c->externalGroup();
    $canOpen = fn (User $user) => collect($this->actingAs($user)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertOk()->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['group_id'] => $row['can_open']])->all();

    expect($canOpen($c->receiverLogistics))->toBe([$c->outOfToleranceGroup->id => true])
        ->and($canOpen($c->carrierLogistics))->toEqualCanonicalizing([$c->outOfToleranceGroup->id => true, $external->id => false])
        ->and($canOpen($c->staff))->toEqualCanonicalizing([$c->outOfToleranceGroup->id => false, $external->id => false]);
});

test('spec 019 T021 contracts §1: forma de una fila de conciliación, con la última propuesta', function () {
    $c = $this->c;
    $f = citFixture($this);
    $conciliation = $f['awaitingReceiver'];
    ConciliationProposal::factory()->rejected()->create(['conciliation_id' => $conciliation->id, 'quantity_kg' => '80.000']);
    $last = ConciliationProposal::factory()->create(['conciliation_id' => $conciliation->id, 'quantity_kg' => '92.500']);
    $group = $conciliation->group->load('reception.route', 'treatment');

    $row = $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=awaiting_other')->assertOk()->json('data.0');

    expect($row)->toBe([
        'uuid' => $conciliation->uuid,
        'reference_number' => $conciliation->reference_number,
        'status' => 'OPEN',
        'status_name' => $conciliation->conciliationStatus->name,
        'mode' => 'BILATERAL',
        'awaiting_organization' => ['id' => $c->receiver->id, 'name' => $c->receiver->legal_name],
        'last_proposal' => [
            'quantity_kg' => '92.500',
            'organization' => ['id' => $c->carrier->id, 'name' => $c->carrier->legal_name],
            'created_at' => $last->fresh()->created_at->toIso8601ZuluString(),
        ],
        'agreed_quantity_kg' => null,
        'group_id' => $group->id,
        'reception_uuid' => $group->reception->uuid,
        'route' => ['id' => $group->reception->route->id, 'code' => $group->reception->route->route_code],
        'weighed_at' => $group->reception->weighed_at->toIso8601ZuluString(),
        'receiving_branch' => ['id' => $c->plant->id, 'name' => 'Planta B'],
        'treatment' => ['id' => $group->treatment->id, 'name' => $group->treatment->name],
        'gestor' => ['id' => $c->receiver->id, 'name' => $c->receiver->legal_name],
        'carrier_organization' => ['id' => $c->carrier->id, 'name' => $c->carrier->legal_name],
        'receiving_organization' => ['id' => $c->receiver->id, 'name' => $c->receiver->legal_name],
        'loaded_weight_kg' => '100.000',
        'declared_unload_kg' => '100.000',
        'received_weight_kg' => '90.000',
        'discrepancy_kg' => '-10.000',
        'discrepancy_percentage' => '-10.00',
        'tolerance_percent' => '2.00',
    ]);

    $agreedRow = $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=agreed')->assertOk()->json('data.0');
    expect($agreedRow)->toMatchArray(['status' => 'AGREED', 'awaiting_organization' => null, 'last_proposal' => null, 'agreed_quantity_kg' => '95.000']);
});

test('spec 019 T021 FR-020 US2-5: pestañas del staff; ve todas las organizaciones', function () {
    $f = citFixture($this);
    $c = $this->c;

    expect(citTab($this, $c->staff, 'open'))->toBe(citKeys([$f['awaitingReceiver'], $f['awaitingCarrier'], $f['foreignOpen']]))
        ->and(citTab($this, $c->staff, 'agreed'))->toBe([$f['agreed']->uuid])
        ->and(citTab($this, $c->staff, 'to_conciliate', key: 'group_id'))->toBe(citKeys([$c->outOfToleranceGroup, $f['foreignGroup']], 'id'));
});

test('spec 019 T021 contracts §1: una pestaña que no corresponde al actor, o ninguna, responde 422', function (string $who, ?string $tab) {
    $this->actingAs($this->c->{$who})
        ->getJson('/api/admin/conciliations'.($tab === null ? '' : '?tab='.$tab))
        ->assertUnprocessable()->assertJsonValidationErrors('tab');
})->with([
    'staff awaiting_me' => ['staff', 'awaiting_me'],
    'staff awaiting_other' => ['staff', 'awaiting_other'],
    'tenant open' => ['carrierLogistics', 'open'],
    'desconocida' => ['carrierLogistics', 'archived'],
    'sin pestaña' => ['carrierLogistics', null],
]);

test('spec 019 T021 R4: sin conciliations.read responde 403', function () {
    $this->actingAs($this->c->carrierDriver)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertForbidden();
    $this->actingAs($this->c->carrierDriver)->getJson('/api/admin/conciliations/filters')->assertForbidden();
    $this->actingAs($this->c->carrierDriver)->getJson('/api/admin/conciliations/groups/'.$this->c->outOfToleranceGroup->id)->assertForbidden();
});

test('spec 019 T021 FR-016 US2-3: la tercera organización no ve nada de A y B, y A no ve lo de C', function () {
    $f = citFixture($this);
    $c = $this->c;

    expect(citTab($this, $c->strangerLogistics, 'to_conciliate', key: 'group_id'))->toBe([$f['foreignGroup']->id])
        ->and(citTab($this, $c->strangerLogistics, 'awaiting_other'))->toBe([$f['foreignOpen']->uuid])
        ->and(citTab($this, $c->strangerLogistics, 'awaiting_me'))->toBe([])
        ->and(citTab($this, $c->strangerLogistics, 'agreed'))->toBe([])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_other'))->not->toContain($f['foreignOpen']->uuid);
});

test('spec 019 T021 FR-020: filtros por contraparte, sede y fechas de pesaje', function () {
    $c = $this->c;
    $f = citFixture($this);
    $otherReceiver = CollectionRouteScenario::organization('GESTOR');
    $otherPlant = Branch::factory()->create(['organization_id' => $otherReceiver->id, 'name' => 'Planta E']);
    $otherGroup = citGroup($c->carrier, $otherPlant, ['weighed_at' => '2026-03-10 15:00:00']);
    $otherOpen = citOpen($c, citGroup($c->carrier, $otherPlant, ['weighed_at' => '2026-03-20 15:00:00']), $otherReceiver);

    expect(citTab($this, $c->carrierLogistics, 'to_conciliate', ['counterpart_organization_id' => $otherReceiver->id], 'group_id'))->toBe([$otherGroup->id])
        ->and(citTab($this, $c->carrierLogistics, 'to_conciliate', ['receiving_branch_id' => $c->plant->id], 'group_id'))->toBe([$c->outOfToleranceGroup->id])
        ->and(citTab($this, $c->carrierLogistics, 'to_conciliate', ['weighed_from' => '2026-03-01', 'weighed_to' => '2026-03-15'], 'group_id'))->toBe([$otherGroup->id])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_other', ['counterpart_organization_id' => $otherReceiver->id]))->toBe([$otherOpen->uuid])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_other', ['receiving_branch_id' => $c->plant->id]))->toBe([$f['awaitingReceiver']->uuid])
        ->and(citTab($this, $c->carrierLogistics, 'awaiting_other', ['weighed_from' => '2026-03-16', 'weighed_to' => '2026-03-31']))->toBe([$otherOpen->uuid])
        // La receptora filtra por la transportadora.
        ->and(citTab($this, $c->receiverLogistics, 'awaiting_me', ['counterpart_organization_id' => $c->carrier->id]))->toBe([$f['awaitingReceiver']->uuid])
        ->and(citTab($this, $c->receiverLogistics, 'awaiting_me', ['counterpart_organization_id' => $otherReceiver->id]))->toBe([])
        // El staff filtra por cualquiera de las dos partes.
        ->and(citTab($this, $c->staff, 'open', ['counterpart_organization_id' => $f['d']->id]))->toBe([$f['foreignOpen']->uuid]);

    $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate&weighed_from=2026-03-15&weighed_to=2026-03-01')
        ->assertUnprocessable()->assertJsonValidationErrors('weighed_to');
});

test('spec 019 T021 contracts §1: paginación hasta 50 con meta', function () {
    $c = $this->c;
    citGroup($c->carrier, $c->plant);
    citGroup($c->carrier, $c->plant);

    $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate&per_page=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'per_page' => 2, 'total' => 3]);

    $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate&per_page=51')
        ->assertUnprocessable()->assertJsonValidationErrors('per_page');
});

test('spec 019 T021: número de consultas acotado, sin N+1 (2 filas y 6 filas, mismas consultas)', function (string $tab) {
    $c = $this->c;
    $make = fn () => $tab === 'to_conciliate'
        ? citGroup($c->carrier, $c->plant)
        : tap(citOpen($c, citGroup($c->carrier, $c->plant), $c->receiver), fn (Conciliation $conciliation) => ConciliationProposal::factory()->create(['conciliation_id' => $conciliation->id]));
    $count = function () use ($c, $tab): int {
        $actor = User::query()->findOrFail($c->carrierLogistics->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($actor)->getJson('/api/admin/conciliations?tab='.$tab)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $make();
    if ($tab !== 'to_conciliate') {
        $make();
    }
    $few = $count();
    foreach (range(1, 4) as $_) {
        $make();
    }

    expect($count())->toBe($few);
})->with(['to_conciliate', 'awaiting_other']);

test('spec 019 T021 contracts §1b: opciones de los filtros solo de lo visible para el tenant', function () {
    $c = $this->c;
    $f = citFixture($this);

    $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations/filters')
        ->assertOk()
        ->assertExactJson(['data' => [
            'counterpart_organizations' => [['id' => $c->receiver->id, 'name' => $c->receiver->legal_name]],
            'receiving_branches' => [['id' => $c->plant->id, 'name' => 'Planta B', 'organization_id' => $c->receiver->id]],
        ]]);

    $this->actingAs($c->receiverLogistics)->getJson('/api/admin/conciliations/filters')
        ->assertOk()
        ->assertJsonPath('data.counterpart_organizations', [['id' => $c->carrier->id, 'name' => $c->carrier->legal_name]]);

    // FR-016: la tercera organización solo ve a D y su planta; nunca A, B ni la Planta B.
    $stranger = $this->actingAs($c->strangerLogistics)->getJson('/api/admin/conciliations/filters')->assertOk();
    expect($stranger->json('data.counterpart_organizations'))->toBe([['id' => $f['d']->id, 'name' => $f['d']->legal_name]])
        ->and($stranger->json('data.receiving_branches'))->toBe([['id' => $f['dPlant']->id, 'name' => 'Planta D', 'organization_id' => $f['d']->id]]);
});

test('spec 019 T021 contracts §1b: el staff recibe todas las transportadoras y receptoras', function () {
    $c = $this->c;
    $f = citFixture($this);

    $data = $this->actingAs($c->staff)->getJson('/api/admin/conciliations/filters')->assertOk()->json('data');

    expect(collect($data['counterpart_organizations'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$c->carrier->id, $c->receiver->id, $c->stranger->id, $f['d']->id])->sort()->values()->all())
        ->and(collect($data['receiving_branches'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$c->plant->id, $f['dPlant']->id])->sort()->values()->all());
});

test('spec 019 T021 contracts §2: comparativo de un grupo sin conciliación, con permisos', function () {
    $c = $this->c;
    $group = $c->outOfToleranceGroup;

    $response = $this->actingAs($c->receiverLogistics)->getJson('/api/admin/conciliations/groups/'.$group->id)->assertOk();

    expect($response->json('data'))->toMatchArray([
        'group_id' => $group->id,
        'mode' => 'BILATERAL',
        'received_weight_kg' => '90.000',
        'permissions' => ['can_open' => true, 'can_register_single_party' => false],
    ])->and($response->json('data'))->not->toHaveKey('can_open');

    $this->actingAs($c->staff)->getJson('/api/admin/conciliations/groups/'.$group->id)
        ->assertOk()->assertJsonPath('data.permissions', ['can_open' => false, 'can_register_single_party' => false]);
});

test('spec 019 T021 contracts §2 R3: un grupo de una sola parte expone can_register_single_party a la transportadora', function () {
    $c = $this->c;
    $external = $c->externalGroup();

    $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations/groups/'.$external->id)
        ->assertOk()
        ->assertJsonPath('data.mode', 'SINGLE_PARTY')
        ->assertJsonPath('data.permissions', ['can_open' => false, 'can_register_single_party' => true]);
});

test('spec 019 T021 contracts §2 (H3): un grupo sin conciliación que no requiere conciliación o de una recepción sin cerrar responde el mismo 404 que uno inexistente', function () {
    config(['app.debug' => false]);
    $c = $this->c;
    $missing = $this->actingAs($c->carrierLogistics)->getJson('/api/admin/conciliations/groups/999999999')->assertNotFound();

    foreach ([$c->withinToleranceGroup, $c->openReceptionGroup()] as $group) {
        foreach ([$c->carrierLogistics, $c->receiverLogistics, $c->staff] as $actor) {
            $hidden = $this->actingAs($actor)->getJson('/api/admin/conciliations/groups/'.$group->id)->assertNotFound();

            expect($hidden->json())->toBe($missing->json());
        }
    }
});

test('spec 019 T021 contracts §2: si ya existe una conciliación, responde su uuid', function () {
    $c = $this->c;
    $conciliation = $c->conciliation($c->outOfToleranceGroup);

    $this->actingAs($c->receiverLogistics)->getJson('/api/admin/conciliations/groups/'.$c->outOfToleranceGroup->id)
        ->assertOk()->assertExactJson(['data' => ['conciliation_uuid' => $conciliation->uuid]]);
});

test('spec 019 T021 FR-016: un grupo no visible responde el mismo 404 que uno inexistente y que el de abrir', function () {
    $c = $this->c;
    $group = $c->outOfToleranceGroup;
    $c->conciliation($group);

    $hidden = $this->actingAs($c->strangerLogistics)->getJson('/api/admin/conciliations/groups/'.$group->id)->assertNotFound();
    $missing = $this->actingAs($c->strangerLogistics)->getJson('/api/admin/conciliations/groups/999999999')->assertNotFound();
    $malformed = $this->actingAs($c->strangerLogistics)->getJson('/api/admin/conciliations/groups/abc')->assertNotFound();
    $store = $this->actingAs($c->strangerLogistics)->postJson('/api/admin/conciliations', [
        'unload_reception_group_id' => $group->id, 'quantity_kg' => '95', 'reason' => 'Acta',
    ])->assertNotFound();

    expect($hidden->json('message'))->toBe('No se encontró el grupo.')
        ->toBe($missing->json('message'))->toBe($malformed->json('message'))->toBe($store->json('message'));
});
