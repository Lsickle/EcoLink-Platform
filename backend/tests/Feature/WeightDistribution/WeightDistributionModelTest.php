<?php

use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionImport;
use App\Models\WeightDistributionLine;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (data-model §1–§4, research R8 y R10, T005): modelos de la
// distribución y su visibilidad.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

function wd20For(WeightDistributionScenario $s, $reception = null, string ...$states): WeightDistribution
{
    $factory = WeightDistribution::factory();

    foreach ($states as $state) {
        $factory = $factory->{$state}();
    }

    return $factory->create(['unload_reception_id' => ($reception ?? $s->reception)->id])->fresh();
}

test('spec 020 R3: la factory toma las partes de la recepción; modo, estado y confirmación', function () {
    $distribution = wd20For($this->s);

    expect($distribution->carrier_organization_id)->toBe($this->s->subgestor->id)
        ->and($distribution->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($distribution->receiving_organization_id)->toBe($this->s->receiver->id)
        ->and($distribution->mode)->toBe(WeightDistribution::MODE_SUBGESTOR)
        ->and($distribution->statusCode())->toBe('DRAFT')
        ->and($distribution->isConfirmed())->toBeFalse()
        ->and($distribution->isAutomatic())->toBeFalse()
        ->and($distribution->version)->toBe(1)
        ->and($distribution->reception->is($this->s->reception))->toBeTrue()
        ->and($this->s->reception->fresh()->weightDistribution->is($distribution))->toBeTrue();

    $confirmed = wd20For($this->s, $this->s->plainCarrierReception(), 'subgestor', 'confirmed');
    $automatic = wd20For($this->s, $this->s->gestorPickupReception(), 'automatic', 'confirmed');

    expect($confirmed->statusCode())->toBe('CONFIRMED')
        ->and($confirmed->isConfirmed())->toBeTrue()
        ->and($confirmed->confirmed_by_user_id)->not->toBeNull()
        ->and($automatic->isAutomatic())->toBeTrue()
        ->and($automatic->confirmed_by_user_id)->toBeNull();
});

test('spec 020 data-model: estado, versión, confirmación, huella y modo no se asignan en masa', function () {
    $distribution = new WeightDistribution([
        'mode' => WeightDistribution::MODE_AUTOMATIC,
        'weight_distribution_status_id' => 99,
        'version' => 7,
        'confirmed_at' => now(),
        'confirmed_by_user_id' => 1,
        'structure_hash' => 'x',
        'unload_reception_id' => $this->s->reception->id,
    ]);

    expect($distribution->mode)->toBeNull()
        ->and($distribution->weight_distribution_status_id)->toBeNull()
        ->and($distribution->confirmed_at)->toBeNull()
        ->and($distribution->confirmed_by_user_id)->toBeNull()
        ->and($distribution->structure_hash)->toBeNull()
        ->and($distribution->unload_reception_id)->toBe($this->s->reception->id);
});

test('spec 020 data-model: grupos, líneas e imports con sus relaciones', function () {
    $distribution = wd20For($this->s);
    $group = WeightDistributionGroup::factory()->create([
        'weight_distribution_id' => $distribution->id,
        'unload_reception_group_id' => $this->s->groupA->id,
        'base_kg' => '101.000',
    ]);
    $line = WeightDistributionLine::factory()->create([
        'weight_distribution_group_id' => $group->id,
        'unload_reception_group_item_id' => $this->s->items['A1']->id,
        'generator_organization_id' => $this->s->generators[1]->id,
        'generator_branch_id' => $this->s->branches[1]->id,
        'waste_id' => $this->s->wastes[1]->id,
    ]);
    $import = WeightDistributionImport::factory()->create(['weight_distribution_id' => $distribution->id]);

    expect($distribution->groups->pluck('id')->all())->toBe([$group->id])
        ->and($distribution->lines->pluck('id')->all())->toBe([$line->id])
        ->and($distribution->imports->pluck('id')->all())->toBe([$import->id])
        ->and($line->weight_distribution_id)->toBe($distribution->id)
        ->and($line->group->is($group))->toBeTrue()
        ->and($line->groupItem->is($this->s->items['A1']))->toBeTrue()
        ->and($line->generator->is($this->s->generators[1]))->toBeTrue()
        ->and($line->branch->is($this->s->branches[1]))->toBeTrue()
        ->and($line->waste->is($this->s->wastes[1]))->toBeTrue()
        ->and($group->receptionGroup->is($this->s->groupA))->toBeTrue()
        ->and($group->base_kg)->toBe('101.000')
        ->and($import->uuid)->not->toBeNull()
        ->and($import->created_at)->not->toBeNull();
});

test('spec 020 R8: visibleTo deja ver a la transportadora y a la receptora PLATFORM con weight_distributions.read', function () {
    $distribution = wd20For($this->s);

    foreach ([$this->s->subgestorLogistics, $this->s->subgestorAdmin, $this->s->subgestorOperations, $this->s->receiverLogistics] as $actor) {
        expect(WeightDistribution::query()->visibleTo($actor)->pluck('id')->all())->toBe([$distribution->id]);
    }
});

test('spec 020 R8: la receptora de una recepción EXTERNAL no ve; la transportadora sí', function () {
    $external = $this->s->externalReception();
    $distribution = wd20For($this->s, $external);
    $referenceUser = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);

    expect(WeightDistribution::query()->visibleTo($referenceUser)->count())->toBe(0)
        ->and(WeightDistribution::query()->visibleTo($this->s->subgestorLogistics)->pluck('id')->all())->toBe([$distribution->id]);
});

test('spec 020 R8: no ven la organización ajena, un rol sin permiso ni un usuario sin organización', function () {
    wd20For($this->s);

    foreach ([$this->s->strangerLogistics, $this->s->subgestorDriver, actorWithSeededRoles(['LOGÍSTICA'])] as $actor) {
        expect(WeightDistribution::query()->visibleTo($actor)->count())->toBe(0);
    }
});

test('spec 020 R8: el staff con weight_distributions.read ve todas', function () {
    wd20For($this->s);
    wd20For($this->s, $this->s->externalReception());

    expect(WeightDistribution::query()->visibleTo($this->s->staff)->count())->toBe(2);
});
