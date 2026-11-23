<?php

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\File;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Services\DocumentSequence;
use Database\Seeders\ConciliationStatusSeeder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ConciliationScenario;

// Spec 019 (data-model §1, §2 y §5, research R4 y R10, T005): modelos
// `Conciliation` y `ConciliationProposal`, y lo que el grupo de la spec 015
// expone a la conciliación y a la distribución.

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
});

test('spec 019 R10: conciliatedWeightKg() es lo recibido si el grupo no requiere conciliación', function () {
    expect($this->c->withinToleranceGroup->conciliatedWeightKg())->toBe($this->c->withinToleranceGroup->received_weight_kg)
        ->and($this->c->withinToleranceGroup->conciliatedWeightKg())->not->toBeNull();
});

test('spec 019 R10: conciliatedWeightKg() es null mientras la conciliación no exista o esté abierta', function () {
    $group = $this->c->outOfToleranceGroup;

    expect($group->conciliatedWeightKg())->toBeNull();

    $this->c->conciliation($group);

    expect($group->fresh()->conciliatedWeightKg())->toBeNull();
});

test('spec 019 R10: conciliatedWeightKg() es la cantidad acordada (incluido un 0 acordado)', function () {
    $group = $this->c->outOfToleranceGroup;
    $this->c->conciliation($group, agreed: '0.000');

    expect($group->fresh()->conciliatedWeightKg())->toBe('0.000');
});

test('spec 019 R4: visibleTo deja ver la conciliación a la transportadora y a la receptora con conciliations.read', function () {
    $conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);

    foreach ([$this->c->carrierLogistics, $this->c->receiverOperations, $this->c->carrierAdmin] as $actor) {
        expect(Conciliation::query()->visibleTo($actor)->pluck('id')->all())->toBe([$conciliation->id]);
    }
});

test('spec 019 R4: visibleTo no deja ver a una organización ajena, a un rol sin permiso ni a un usuario sin organización', function () {
    $this->c->conciliation($this->c->outOfToleranceGroup);

    foreach ([$this->c->strangerLogistics, $this->c->carrierDriver, actorWithSeededRoles(['LOGÍSTICA'])] as $actor) {
        expect(Conciliation::query()->visibleTo($actor)->count())->toBe(0);
    }
});

test('spec 019 R4: el staff con conciliations.read ve todas las conciliaciones', function () {
    $this->c->conciliation($this->c->outOfToleranceGroup);
    Conciliation::factory()->create();

    expect(Conciliation::query()->visibleTo($this->c->staff)->count())->toBe(2);
});

test('spec 019 R4: findVisibleOrFail responde el mismo 404 a un uuid ajeno, inexistente o mal formado', function () {
    $conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);

    expect(Conciliation::findVisibleOrFail($conciliation->uuid, $this->c->carrierLogistics)->id)->toBe($conciliation->id);

    foreach ([$conciliation->uuid, (string) Str::uuid(), 'no-es-un-uuid'] as $uuid) {
        try {
            Conciliation::findVisibleOrFail($uuid, $this->c->strangerLogistics);
            $this->fail('Debió responder 404.');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(404)
                ->and($exception->getMessage())->toBe(Conciliation::NOT_FOUND_MESSAGE);
        }
    }
});

test('spec 019 FR-020: awaitingConciliationFor = fuera de tolerancia, recepción cerrada, sin conciliación y del actor', function () {
    $group = $this->c->outOfToleranceGroup;

    expect(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->carrierLogistics)->pluck('id')->all())->toBe([$group->id])
        ->and(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->receiverOperations)->pluck('id')->all())->toBe([$group->id])
        ->and(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->strangerLogistics)->count())->toBe(0)
        ->and(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->staff)->pluck('id')->all())->toContain($group->id)
        ->and(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->staff)->pluck('id')->all())->not->toContain($this->c->withinToleranceGroup->id)
        ->and(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->carrierLogistics)->pluck('id')->all())->not->toContain($this->c->openReceptionGroup()->id);

    $this->c->conciliation($group);

    expect(UnloadReceptionGroup::query()->awaitingConciliationFor($this->c->carrierLogistics)->count())->toBe(0);
});

test('spec 019 data-model §1: relaciones, estado y propuesta pendiente', function () {
    $conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);
    $first = ConciliationProposal::factory()->rejected()->create(['conciliation_id' => $conciliation->id, 'sequence' => 1]);
    $second = ConciliationProposal::factory()->create(['conciliation_id' => $conciliation->id, 'sequence' => 2]);

    $conciliation = $conciliation->fresh();

    expect($conciliation->group->id)->toBe($this->c->outOfToleranceGroup->id)
        ->and($conciliation->reception->id)->toBe($this->c->reception->id)
        ->and($conciliation->route->id)->toBe($this->c->reception->transport_route_id)
        ->and($conciliation->carrierOrganization->id)->toBe($this->c->carrier->id)
        ->and($conciliation->receivingOrganization->id)->toBe($this->c->receiver->id)
        ->and($conciliation->awaitingOrganization->id)->toBe($this->c->receiver->id)
        ->and($conciliation->statusCode())->toBe('OPEN')
        ->and($conciliation->isAgreed())->toBeFalse()
        ->and($conciliation->proposals->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($conciliation->pendingProposal->id)->toBe($second->id)
        ->and($this->c->outOfToleranceGroup->fresh()->conciliation->id)->toBe($conciliation->id);
});

test('spec 019 data-model §1: agreed_*, awaiting_organization_id y conciliation_status_id no son asignables en masa', function () {
    $fillable = (new Conciliation)->getFillable();

    expect($fillable)->not->toContain('agreed_quantity_kg', 'agreed_at', 'agreed_by_user_id', 'agreed_by_organization_id', 'awaiting_organization_id', 'conciliation_status_id', 'version');
});

test('spec 019 factories: estados open, agreed y singleParty', function () {
    $this->seed(ConciliationStatusSeeder::class);

    $open = Conciliation::factory()->open()->create();
    $agreed = Conciliation::factory()->agreed('12.500')->create();
    $single = Conciliation::factory()->singleParty()->create();

    expect($open->statusCode())->toBe('OPEN')
        ->and($open->awaiting_organization_id)->toBe($open->receiving_organization_id)
        ->and($agreed->statusCode())->toBe('AGREED')
        ->and($agreed->isAgreed())->toBeTrue()
        ->and($agreed->agreed_quantity_kg)->toBe('12.500')
        ->and($agreed->awaiting_organization_id)->toBeNull()
        ->and($single->mode)->toBe(Conciliation::MODE_SINGLE_PARTY)
        ->and($single->isAgreed())->toBeTrue()
        ->and($single->agreed_by_organization_id)->toBe($single->carrier_organization_id);
});

test('spec 019 R7: CONCILIATION_PROPOSAL resuelve a ConciliationProposal y evidence() lista sus archivos', function () {
    $proposal = ConciliationProposal::factory()->create();
    $file = File::factory()->create([
        'entity_type' => 'CONCILIATION_PROPOSAL', 'entity_id' => $proposal->id, 'file_category' => 'CONCILIATION_EVIDENCE',
    ]);
    File::factory()->create(['entity_type' => 'WASTE', 'entity_id' => $proposal->id]);

    expect(File::ENTITY_MODELS['CONCILIATION_PROPOSAL'])->toBe(ConciliationProposal::class)
        ->and($file->resolveEntity()?->id)->toBe($proposal->id)
        ->and($proposal->evidence->pluck('id')->all())->toBe([$file->id]);
});

test('spec 019 R6: DocumentSequence::CONCILIATION', function () {
    expect(DocumentSequence::CONCILIATION)->toBe('CONCILIATION')
        ->and(UnloadReception::STATUS_CLOSED)->toBe('CLOSED');
});
