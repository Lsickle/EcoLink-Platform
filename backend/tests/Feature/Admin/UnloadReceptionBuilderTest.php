<?php

use App\Models\BranchTreatment;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\WasteServiceRequestItem;
use App\Services\UnloadReceptionBuilder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US1, T008, FR-001 a FR-004, decisión 1, research R2): lo que va a
// bordo para la planta del punto, agrupado por tratamiento + gestor, y lo que
// "sigue a bordo" para otros descargues.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

/**
 * Ítems activos de la recolección, en orden de id.
 *
 * @return list<TransportScheduleItem>
 */
function urbItems(TransportRouteStop $stop): array
{
    return TransportScheduleItem::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->orderBy('id')->get()->all();
}

/** Recoge la parada y fija el peso real de cada ítem (NULL = sin peso). */
function urbCollect($test, TransportRouteStop $stop, array $weights): void
{
    $test->m->collect($stop);

    foreach (urbItems($stop) as $index => $item) {
        $item->forceFill(['actual_weight_kg' => $weights[$index]])->save();
    }
}

/** El grupo del tratamiento de sede indicado. */
function urbGroup(array $built, BranchTreatment $treatment): array
{
    return collect($built['groups'])->firstWhere('treatment_id', $treatment->treatment_id)
        ?? throw new LogicException('Sin grupo para el tratamiento.');
}

test('FR-001, decisión 1: grupos por tratamiento + gestor con kg, residuos y generadores', function () {
    $otherTreatment = BranchTreatment::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->plant1->id]);
    [$bKg] = urbItems($this->m->pickupB);
    $bKg->wasteServiceRequestItem->wasteTreatmentApproval->forceFill(['branch_treatment_id' => $otherTreatment->id])->save();

    urbCollect($this, $this->m->pickupA, [120]);
    urbCollect($this, $this->m->pickupB, [300, 50]);

    $built = UnloadReceptionBuilder::forStop($this->m->unload->fresh());

    expect($built['groups'])->toHaveCount(2)
        ->and(urbGroup($built, $this->s->plant1Treatment))->toMatchArray([
            'gestor_organization_id' => $this->s->gestor->id,
            'waste_count' => 2, 'generator_count' => 2,
            'loaded_weight_kg' => '170.000', 'missing_weight_count' => 0,
        ])
        ->and(urbGroup($built, $otherTreatment))->toMatchArray([
            'gestor_organization_id' => $this->s->gestor->id,
            'waste_count' => 1, 'generator_count' => 1,
            'loaded_weight_kg' => '300.000', 'missing_weight_count' => 0,
        ])
        ->and(collect(urbGroup($built, $otherTreatment)['items'])->pluck('transport_schedule_item_id')->all())->toBe([$bKg->id])
        ->and($built['still_on_board'])->toBe([]);
});

test('decisión 1: residuos con nombres distintos y el mismo tratamiento y gestor van en un solo grupo', function () {
    urbCollect($this, $this->m->pickupA, [120]);
    urbCollect($this, $this->m->pickupB, [300, 50]);

    $names = collect([...urbItems($this->m->pickupA), ...urbItems($this->m->pickupB)])->map(fn ($item) => $item->waste->name)->unique();
    $built = UnloadReceptionBuilder::forStop($this->m->unload->fresh());

    expect($names)->toHaveCount(3)
        ->and($built['groups'])->toHaveCount(1)
        ->and($built['groups'][0])->toMatchArray([
            'treatment_id' => $this->s->plant1Treatment->treatment_id,
            'gestor_organization_id' => $this->s->gestor->id,
            'waste_count' => 3, 'generator_count' => 2, 'loaded_weight_kg' => '470.000',
        ])
        ->and($built['groups'][0]['items'])->toHaveCount(3);
});

test('FR-003: lo recogido que va a otro descargue del recorrido sale en "sigue a bordo"', function () {
    $laterUnload = TransportRouteStop::factory()->unload($this->s->plant2)->create([
        'transport_route_id' => $this->m->route->id, 'stop_sequence' => 4, 'execution_status' => TransportRouteStop::STATUS_PENDING,
    ]);
    $this->m->pickupB->forceFill(['unload_stop_id' => $laterUnload->id])->save();

    urbCollect($this, $this->m->pickupA, [120]);
    urbCollect($this, $this->m->pickupB, [300, 50]);

    $built = UnloadReceptionBuilder::forStop($this->m->unload->fresh());

    expect($built['groups'])->toHaveCount(1)
        ->and($built['groups'][0])->toMatchArray(['waste_count' => 1, 'generator_count' => 1, 'loaded_weight_kg' => '120.000'])
        ->and($built['still_on_board'])->toHaveCount(1)
        ->and($built['still_on_board'][0])->toMatchArray([
            'treatment_id' => $this->s->plant1Treatment->treatment_id,
            'gestor_organization_id' => $this->s->gestor->id,
            'loaded_weight_kg' => '350.000',
            'reason' => 'OTHER_PLANT',
        ]);
});

test('FR-004: un ítem sin peso suma missing_weight_count y no suma kg', function () {
    urbCollect($this, $this->m->pickupA, [120]);
    urbCollect($this, $this->m->pickupB, [300, null]);
    [, $bM3] = urbItems($this->m->pickupB);

    $group = UnloadReceptionBuilder::forStop($this->m->unload->fresh())['groups'][0];

    expect($group)->toMatchArray(['waste_count' => 3, 'loaded_weight_kg' => '420.000', 'missing_weight_count' => 1])
        ->and(collect($group['items'])->firstWhere('transport_schedule_item_id', $bM3->id)['loaded_weight_kg'])->toBeNull();
});

test('edge case: las recolecciones no recogidas quedan fuera', function () {
    urbCollect($this, $this->m->pickupA, [120]);
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", [
        'expected_version' => $route->version, 'reason' => 'Cerrado.',
    ])->assertOk();

    $built = UnloadReceptionBuilder::forStop($this->m->unload->fresh());

    expect($built['groups'])->toHaveCount(1)
        ->and($built['groups'][0])->toMatchArray(['waste_count' => 1, 'generator_count' => 1, 'loaded_weight_kg' => '120.000'])
        ->and($built['still_on_board'])->toBe([]);
});

test('edge case (reemplaza T047a de la 014): el residuo adicional entra en su grupo', function () {
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    AdditionalWaste::add($this, $this->s->gestorUser, $this->m->pickupA, $approval->id, $this->m->unload->id)->assertCreated();
    $added = TransportScheduleItem::query()
        ->whereIn('waste_service_request_item_id', WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->select('id'))
        ->sole();

    urbCollect($this, $this->m->pickupA, collect(urbItems($this->m->pickupA))->map(fn ($item) => $item->is($added) ? 35 : 120)->all());

    $group = UnloadReceptionBuilder::forStop($this->m->unload->fresh())['groups'][0];

    expect($group)->toMatchArray(['waste_count' => 2, 'generator_count' => 1, 'loaded_weight_kg' => '155.000'])
        ->and(collect($group['items'])->pluck('transport_schedule_item_id'))->toContain($added->id);
});

test('edge case: en la cadena el gestor del grupo es la organización dueña de la sede del tratamiento', function () {
    $this->m->withChainFlow();
    urbCollect($this, $this->m->pickupC, [500]);

    $group = UnloadReceptionBuilder::forStop($this->m->chainUnload->fresh())['groups'][0];

    expect($this->m->chainRoute->organization_id)->toBe($this->s->subgestor->id)
        ->and($group)->toMatchArray([
            'treatment_id' => $this->s->plant1Treatment->treatment_id,
            'gestor_organization_id' => $this->s->gestor->id,
            'waste_count' => 1, 'generator_count' => 1, 'loaded_weight_kg' => '500.000',
        ]);
});

test('edge case: en la delegada, descargando en la planta del Subgestor, el gestor del grupo sigue siendo el dueño del tratamiento', function () {
    $this->m->withDelegatedFlow();
    urbCollect($this, $this->m->pickupC, [400]);

    $group = UnloadReceptionBuilder::forStop($this->m->chainUnload->fresh())['groups'][0];

    expect($this->m->chainUnload->unload_branch_id)->toBe($this->s->subgestorPlant->id)
        ->and($group)->toMatchArray([
            'gestor_organization_id' => $this->s->gestor->id,
            'loaded_weight_kg' => '400.000',
        ]);
});
