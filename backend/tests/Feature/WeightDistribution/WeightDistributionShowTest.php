<?php

use App\Models\User;
use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\Support\WeightDistributionScenario;
use Tests\Support\WeightDistributionTemplateFile as Tpl;

// Spec 020 (US1, T013; contracts §2; FR-005, FR-017): detalle de una
// distribución con la matriz, sus grupos y los permisos del actor.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
});

function wd20shShow($test, User $actor, WeightDistribution|string $distribution): TestResponse
{
    $uuid = $distribution instanceof WeightDistribution ? $distribution->uuid : $distribution;

    return $test->actingAs($actor)->getJson("/api/admin/weight-distributions/{$uuid}");
}

test('spec 020 contracts §2 FR-005: forma del detalle con grupos, columnas, filas y celdas', function () {
    $response = wd20shShow($this, $this->s->subgestorLogistics, $this->distribution)->assertOk()
        ->assertJsonPath('data.uuid', $this->distribution->uuid)
        ->assertJsonPath('data.mode', 'SUBGESTOR')
        ->assertJsonPath('data.status', ['code' => 'DRAFT', 'name' => 'Borrador'])
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.structure_hash', $this->distribution->structure_hash)
        ->assertJsonPath('data.reception.uuid', $this->s->reception->uuid)
        ->assertJsonPath('data.reception.route_code', $this->s->reception->route->route_code)
        ->assertJsonPath('data.reception.receiving_organization.id', $this->s->receiver->id)
        ->assertJsonPath('data.confirmed_at', null)
        ->assertJsonPath('data.confirmed_by', null)
        ->assertJsonCount(1, 'data.timeline')
        ->assertJsonPath('data.timeline.0.type', 'CREATED')
        ->assertJsonPath('data.permissions', ['manage' => true, 'annul' => false])
        ->assertJsonCount(2, 'data.groups')
        ->assertJsonCount(3, 'data.columns')
        ->assertJsonCount(3, 'data.rows')
        ->assertJsonCount(4, 'data.cells')
        ->assertJsonStructure(['data' => [
            'groups' => [['id', 'treatment' => ['id', 'name'], 'gestor' => ['id', 'name'], 'base_kg', 'base_source', 'conciliation_uuid', 'sum_kg', 'difference_kg']],
            'columns' => [['key', 'group_id', 'waste' => ['id', 'name']]],
            'rows' => [['key', 'generator' => ['id', 'name'], 'branch' => ['id', 'name']]],
        ]]);

    expect($response->json('data.groups.0'))->toMatchArray([
        'treatment' => ['id' => $this->s->treatmentA->id, 'name' => 'A Incineración'],
        'base_kg' => '101.000', 'base_source' => 'SCALE', 'conciliation_uuid' => null, 'sum_kg' => '101.000', 'difference_kg' => '0.000',
    ]);

    $groupBId = $response->json('data.groups.1.id');
    $twoLines = WeightDistributionMatrix::cellKey($groupBId, $this->s->wastes[2]->id, $this->s->branches[1]->id);
    $noWeight = WeightDistributionMatrix::cellKey($groupBId, $this->s->wastes[3]->id, $this->s->branches[3]->id);

    expect($response->json("data.cells.{$twoLines}"))->toBe(['quantity_kg' => '30.300', 'suggested_kg' => '30.300', 'loaded_kg' => '30.000', 'line_count' => 2])
        ->and($response->json("data.cells.{$noWeight}"))->toBe(['quantity_kg' => '0.000', 'suggested_kg' => '0.000', 'loaded_kg' => null, 'line_count' => 1]);
});

test('spec 020 FR-005: las celdas sin carga no aparecen', function () {
    $response = wd20shShow($this, $this->s->subgestorLogistics, $this->distribution)->assertOk();
    $groupA = $response->json('data.groups.0.id');

    expect($response->json('data.cells'))->not->toHaveKey(WeightDistributionMatrix::cellKey($groupA, $this->s->wastes[2]->id, $this->s->branches[1]->id))
        ->and($response->json('data.cells'))->not->toHaveKey(WeightDistributionMatrix::cellKey($groupA, $this->s->wastes[1]->id, $this->s->branches[3]->id));
});

test('spec 020 R8: permissions.manage según la policy (receptora y staff ven sin gestionar; confirmada, nadie)', function () {
    wd20shShow($this, $this->s->receiverLogistics, $this->distribution)->assertOk()->assertJsonPath('data.permissions.manage', false);
    wd20shShow($this, $this->s->staff, $this->distribution)->assertOk()->assertJsonPath('data.permissions.manage', false);

    $automatic = app(WeightDistributionReadiness::class)->evaluate($this->s->plainCarrierReception())['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $automatic->carrier_organization_id);
    wd20shShow($this, $carrier, $automatic)->assertOk()
        ->assertJsonPath('data.mode', 'AUTOMATIC')
        ->assertJsonPath('data.status.code', 'CONFIRMED')
        ->assertJsonPath('data.confirmed_by', null)
        ->assertJsonPath('data.permissions.manage', false);
});

test('spec 020 FR-017: 404 idéntico para la ajena, la receptora EXTERNAL y un uuid mal formado; 403 sin el permiso de lectura', function () {
    $missing = wd20shShow($this, $this->s->strangerLogistics, 'no-es-uuid')->assertNotFound();
    $stranger = wd20shShow($this, $this->s->strangerLogistics, $this->distribution)->assertNotFound();

    $external = app(WeightDistributionReadiness::class)->evaluate($this->s->externalReception())['distribution'];
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);
    $referenceResponse = wd20shShow($this, $reference, $external)->assertNotFound();

    expect($stranger->json('message'))->toBe($missing->json('message'))->toBe($referenceResponse->json('message'));

    wd20shShow($this, $this->s->subgestorDriver, $this->distribution)->assertForbidden();
});

test('spec 020 contracts §2: consultas acotadas, sin crecer con las líneas', function () {
    $count = function (WeightDistribution $distribution): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        wd20shShow($this, $this->s->subgestorLogistics, $distribution)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count($this->distribution);
    $small = $count($this->distribution);

    $reception = $this->s->externalReception();
    $this->s->group($reception, $this->s->treatmentB, $this->s->subgestor, '60.000', [
        'M1' => [1, 1, '10.000'], 'M2' => [2, 1, '10.000'], 'M3' => [3, 1, '10.000'],
        'M4' => [1, 2, '10.000'], 'M5' => [2, 2, '10.000'], 'M6' => [3, 2, '10.000'],
    ]);
    $large = $count(app(WeightDistributionReadiness::class)->evaluate($reception)['distribution']);

    expect($large)->toBe($small)->and($small)->toBeLessThanOrEqual(25);
});

// ---- US4 (T037, contracts §2, FR-019): línea de tiempo ----

test('spec 020 FR-019: la línea de tiempo trae creación, borradores, plantillas (con errores) y confirmación, en orden', function () {
    $actor = $this->s->subgestorLogistics;
    $cells = array_map(fn (array $cell) => $cell['quantity_kg'], WeightDistributionMatrix::for($this->distribution)->cells());

    $this->travel(1)->minutes();
    $this->actingAs($actor)->putJson("/api/admin/weight-distributions/{$this->distribution->uuid}", ['expected_version' => 1, 'cells' => $cells])->assertOk();

    $this->travel(1)->minutes();
    $book = Tpl::fetch($this, $actor, $this->distribution->fresh());
    $sheet = Tpl::sheet($book);
    $firstCell = array_key_first($cells);
    $sheet->setCellValueExplicit(Tpl::coordinate($book, $firstCell), 'x', DataType::TYPE_STRING);
    Tpl::import($this, $actor, $this->distribution, Tpl::upload($book))->assertUnprocessable();

    $this->travel(1)->minutes();
    $sheet->setCellValue(Tpl::coordinate($book, $firstCell), (float) $cells[$firstCell]);
    Tpl::import($this, $actor, $this->distribution, Tpl::upload($book))->assertOk();

    $this->travel(1)->minutes();
    $this->actingAs($actor)->postJson("/api/admin/weight-distributions/{$this->distribution->uuid}/confirm", ['expected_version' => 3])->assertOk();

    $timeline = wd20shShow($this, $this->s->receiverLogistics, $this->distribution)->assertOk()->json('data.timeline');
    $name = $actor->person?->full_name ?? $actor->username;
    $organization = ['name' => $this->s->subgestor->legal_name];

    expect(array_column($timeline, 'type'))->toBe(['CREATED', 'DRAFT_SAVED', 'IMPORT_REJECTED', 'IMPORT_ACCEPTED', 'CONFIRMED'])
        ->and($timeline[0])->toMatchArray(['user' => null, 'detail' => ['mode' => 'SUBGESTOR']])
        ->and($timeline[1])->toMatchArray(['user' => ['name' => $name], 'organization' => $organization])
        ->and($timeline[2])->toMatchArray(['user' => ['name' => $name], 'organization' => $organization, 'detail' => ['error_count' => 1]])
        ->and($timeline[3]['detail'])->toBe(['error_count' => 0])
        ->and($timeline[4])->toMatchArray(['user' => ['name' => $name], 'organization' => $organization]);

    foreach ($timeline as $event) {
        expect($event['at'])->toBeString()->toEndWith('Z');
    }
    expect(collect($timeline)->pluck('at')->sort()->values()->all())->toBe(array_column($timeline, 'at'));
});

test('spec 020 FR-019 FR-016: la automática trae CREATED y AUTO_CONFIRMED, los dos del sistema', function () {
    $automatic = app(WeightDistributionReadiness::class)->evaluate($this->s->plainCarrierReception(), $this->s->subgestorLogistics)['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $automatic->carrier_organization_id);

    $timeline = wd20shShow($this, $carrier, $automatic)->assertOk()->json('data.timeline');

    expect(array_column($timeline, 'type'))->toBe(['CREATED', 'AUTO_CONFIRMED'])
        ->and(array_column($timeline, 'user'))->toBe([null, null])
        ->and($timeline[0]['detail'])->toBe(['mode' => 'AUTOMATIC']);
});
