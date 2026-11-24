<?php

use App\Models\UnloadReception;
use App\Models\User;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US4, T036; contracts §1, research R10, FR-020, FR-024): bandeja
// de distribuciones con sus cuatro pestañas y los conteos.
//
// Situaciones de la transportadora Subgestor S:
//   - pending: `reception` preparada sin guardar, y `ready` (con base y sin
//     distribución, `needs_preparation`);
//   - draft: `draft` (PLATFORM, borrador guardado);
//   - confirmed: `confirmed` (PLATFORM) y `external` (EXTERNAL);
//   - awaiting_conciliation: `awaiting` (conciliación abierta) y el grupo
//     fuera de tolerancia sin conciliación de `ConciliationScenario`.

beforeEach(function () {
    $s = $this->s = WeightDistributionScenario::make($this);
    $readiness = app(WeightDistributionReadiness::class);

    $this->pending = $readiness->evaluate($s->reception, $s->subgestorLogistics)['distribution'];

    $ready = $s->outOfToleranceReception();
    $s->conciliation($ready['outOfTolerance'], '92.000');
    $this->ready = $ready['reception'];

    $draft = $s->outOfToleranceReception();
    $s->conciliation($draft['outOfTolerance'], '95.000');
    $this->draft = $readiness->evaluate($draft['reception'], $s->subgestorLogistics)['distribution'];
    WeightDistributionService::saveDraft($this->draft, $s->subgestorLogistics, 1, array_map(fn (array $cell) => $cell['quantity_kg'], WeightDistributionMatrix::for($this->draft)->cells()));

    $confirmed = $s->outOfToleranceReception();
    $s->conciliation($confirmed['outOfTolerance'], '90.000');
    $this->confirmed = WeightDistributionService::confirm($readiness->evaluate($confirmed['reception'], $s->subgestorLogistics)['distribution'], $s->subgestorLogistics, 1);

    $this->external = WeightDistributionService::confirm($readiness->evaluate($s->externalReception(), $s->subgestorLogistics)['distribution'], $s->subgestorLogistics, 1);

    $awaiting = $s->outOfToleranceReception();
    $s->conciliation($awaiting['outOfTolerance']);
    $this->awaiting = $awaiting['reception'];
});

function wd20inInbox($test, User $actor, string $tab = 'pending', array $query = []): TestResponse
{
    return $test->actingAs($actor)->getJson('/api/admin/weight-distributions?'.http_build_query(['tab' => $tab, ...$query]));
}

test('spec 020 FR-020 R10: la transportadora ve cada descargue en su pestaña, con los conteos', function () {
    $counts = ['pending' => 2, 'draft' => 1, 'confirmed' => 2, 'awaiting_conciliation' => 2];

    foreach ($counts as $tab => $total) {
        wd20inInbox($this, $this->s->subgestorLogistics, $tab)->assertOk()
            ->assertJsonCount($total, 'data')
            ->assertJsonPath('meta.counts', $counts)
            ->assertJsonPath('meta.total', $total);
    }

    $draft = wd20inInbox($this, $this->s->subgestorLogistics, 'draft')->json('data.0');
    $confirmed = collect(wd20inInbox($this, $this->s->subgestorLogistics, 'confirmed')->json('data'))->pluck('uuid')->all();
    $awaitingRows = collect(wd20inInbox($this, $this->s->subgestorLogistics, 'awaiting_conciliation')->json('data'));
    $awaiting = $awaitingRows->first(fn (array $row) => $row['reception']['uuid'] === $this->awaiting->uuid);

    expect($draft['uuid'])->toBe($this->draft->uuid)
        ->and($draft['draft_saved_at'])->not->toBeNull()
        ->and($confirmed)->toEqualCanonicalizing([$this->confirmed->uuid, $this->external->uuid])
        ->and($awaiting)->toMatchArray(['uuid' => null, 'status' => null, 'mode' => null, 'total_base_kg' => null, 'can_manage' => false])
        ->and($awaitingRows->pluck('reception.uuid')->all())->toContain($this->s->c->outOfToleranceGroup->reception->uuid);
});

test('spec 020 contracts §1: forma de la fila preparada y de la que necesita preparación (FR-024)', function () {
    $rows = collect(wd20inInbox($this, $this->s->subgestorLogistics)->assertOk()->json('data'));
    $prepared = $rows->firstWhere('uuid', $this->pending->uuid);
    $toPrepare = $rows->firstWhere('needs_preparation', true);

    expect($prepared)->toMatchArray([
        'mode' => 'SUBGESTOR',
        'status' => ['code' => 'DRAFT', 'name' => 'Borrador'],
        'group_count' => 2,
        'generator_count' => 3,
        'total_base_kg' => '131.300',
        'draft_saved_at' => null,
        'confirmed_at' => null,
        'can_manage' => true,
        'needs_preparation' => false,
    ])->and($prepared['reception'])->toMatchArray([
        'uuid' => $this->s->reception->uuid,
        'route_code' => $this->s->reception->route->route_code,
        'receiving_organization' => ['id' => $this->s->receiver->id, 'name' => $this->s->receiver->legal_name],
        'mode' => 'PLATFORM',
    ])->and($prepared['reception']['weighed_at'])->not->toBeNull();

    expect($toPrepare)->toMatchArray([
        'uuid' => null, 'status' => null, 'mode' => null, 'group_count' => 2, 'generator_count' => 3, 'can_manage' => true,
    ])->and($toPrepare['reception']['uuid'])->toBe($this->ready->uuid);

    wd20inInbox($this, $this->s->subgestorOperations)->assertOk();
    expect(collect(wd20inInbox($this, $this->s->subgestorAdmin)->json('data'))->firstWhere('needs_preparation', true)['can_manage'])->toBeTrue();
});

test('spec 020 R10 FR-017: la receptora PLATFORM ve solo draft y confirmed de PLATFORM, sin gestionar; pending y awaiting vacías', function () {
    $counts = ['pending' => 0, 'draft' => 1, 'confirmed' => 1, 'awaiting_conciliation' => 0];

    foreach ($counts as $tab => $total) {
        wd20inInbox($this, $this->s->receiverLogistics, $tab)->assertOk()->assertJsonCount($total, 'data')->assertJsonPath('meta.counts', $counts);
    }

    expect(wd20inInbox($this, $this->s->receiverLogistics, 'confirmed')->json('data.0'))->toMatchArray(['uuid' => $this->confirmed->uuid, 'can_manage' => false])
        ->and(wd20inInbox($this, $this->s->receiverLogistics, 'draft')->json('data.0.can_manage'))->toBeFalse();
});

test('spec 020 R10: el staff ve todo sin gestionar; la ajena no ve nada', function () {
    $staff = wd20inInbox($this, $this->s->staff)->assertOk()->assertJsonPath('meta.counts', ['pending' => 2, 'draft' => 1, 'confirmed' => 2, 'awaiting_conciliation' => 2]);
    expect(collect($staff->json('data'))->pluck('can_manage')->unique()->all())->toBe([false]);

    wd20inInbox($this, $this->s->strangerLogistics)->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.counts', ['pending' => 0, 'draft' => 0, 'confirmed' => 0, 'awaiting_conciliation' => 0]);
});

test('spec 020 contracts §1: pestaña desconocida o per_page > 50 → 422; sin weight_distributions.read → 403; por defecto, pending', function () {
    wd20inInbox($this, $this->s->subgestorLogistics, 'otra')->assertUnprocessable()->assertJsonValidationErrors('tab');
    wd20inInbox($this, $this->s->subgestorLogistics, 'pending', ['per_page' => 51])->assertUnprocessable();
    wd20inInbox($this, $this->s->subgestorDriver)->assertForbidden();

    $this->actingAs($this->s->subgestorLogistics)->getJson('/api/admin/weight-distributions')->assertOk()->assertJsonCount(2, 'data');
});

test('spec 020 contracts §1: paginación hasta 50 por página', function () {
    wd20inInbox($this, $this->s->subgestorLogistics, 'confirmed', ['per_page' => 1])->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 2);
});

test('spec 020 contracts §1: consultas acotadas, sin crecer con las filas', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        wd20inInbox($this, $this->s->subgestorLogistics, 'confirmed')->assertOk();
        wd20inInbox($this, $this->s->subgestorLogistics, 'pending')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count();
    $small = $count();

    $readiness = app(WeightDistributionReadiness::class);
    foreach (range(1, 3) as $ignored) {
        $extra = $this->s->outOfToleranceReception();
        $this->s->conciliation($extra['outOfTolerance'], '91.000');
        WeightDistributionService::confirm($readiness->evaluate($extra['reception'], $this->s->subgestorLogistics)['distribution'], $this->s->subgestorLogistics, 1);
        $more = $this->s->outOfToleranceReception();
        $this->s->conciliation($more['outOfTolerance'], '91.000');
    }

    expect($count())->toBe($small);
    expect(UnloadReception::query()->count())->toBeGreaterThan(10);
});
