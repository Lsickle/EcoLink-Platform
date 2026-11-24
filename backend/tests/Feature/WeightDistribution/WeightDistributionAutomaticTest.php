<?php

use App\Models\SecurityLog;
use App\Models\UnloadReception;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionLine;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US3, T021; research R2 y R3; FR-003, FR-016, Clarifications 12
// y 19): sin Subgestor, el sistema reparte en proporción a lo cargado y
// confirma solo, en la misma transacción de la preparación.

beforeEach(function () {
    Notification::fake();
    $this->s = WeightDistributionScenario::make($this);
});

dataset('automatic receptions', [
    'generador en autotransporte' => fn () => $this->s->selfTransportReception(),
    'gestor que recoge' => fn () => $this->s->gestorPickupReception(),
    'transportador sin rol SUBGESTOR' => fn () => $this->s->plainCarrierReception(),
]);

function wd20auEvaluate(UnloadReception $reception, $trigger = null): WeightDistribution
{
    return app(WeightDistributionReadiness::class)->evaluate($reception, $trigger)['distribution'];
}

test('spec 020 FR-016 R3: sin Subgestor queda AUTOMATIC CONFIRMED, sin confirmed_by y con WorkflowLog source = system', function (UnloadReception $reception) {
    $trigger = $this->s->subgestorDriver;
    $distribution = wd20auEvaluate($reception, $trigger);

    expect($distribution->mode)->toBe(WeightDistribution::MODE_AUTOMATIC)
        ->and($distribution->statusCode())->toBe('CONFIRMED')
        ->and($distribution->isConfirmed())->toBeTrue()
        ->and($distribution->confirmed_by_user_id)->toBeNull()
        ->and($distribution->draft_saved_at)->toBeNull();

    $log = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $distribution->id)->sole();
    expect($log->source)->toBe('system')
        ->and($log->user_id)->toBe($trigger->id)
        ->and($log->new_status)->toBe('CONFIRMED');

    foreach (WeightDistributionMatrix::for($distribution)->groups() as $group) {
        expect($group['difference_kg'])->toBe('0.000');
    }
})->with('automatic receptions');

test('spec 020 FR-016 Clarification 12: líneas sin peso reciben 0 y un grupo sin ningún peso se reparte en partes iguales', function () {
    $reception = $this->s->plainCarrierReception();
    $this->s->group($reception, $this->s->treatmentB, $this->s->receiver, '5.050', [
        'N1' => [1, 2, '5.000'],
        'N2' => [2, 2, null],
    ]);
    $this->s->group($reception, $this->s->treatmentB, $this->s->c->stranger, '1.000', [
        'Q1' => [1, 3, null],
        'Q2' => [2, 3, null],
        'Q3' => [3, 3, null],
    ]);

    $distribution = wd20auEvaluate($reception);
    $quantities = WeightDistributionLine::query()->where('weight_distribution_id', $distribution->id)
        ->pluck('quantity_kg', 'unload_reception_group_item_id')->map(fn ($kg) => (string) $kg);
    $items = $this->s->items;

    expect($distribution->statusCode())->toBe('CONFIRMED')
        ->and($quantities[$items['T1']->id])->toBe('15.000')
        ->and($quantities[$items['T2']->id])->toBe('25.000')
        ->and($quantities[$items['N1']->id])->toBe('5.050')
        ->and($quantities[$items['N2']->id])->toBe('0.000')
        ->and($quantities[$items['Q1']->id])->toBe('0.334')
        ->and($quantities[$items['Q2']->id])->toBe('0.333')
        ->and($quantities[$items['Q3']->id])->toBe('0.333');
});

test('spec 020 R11: registra WEIGHT_DISTRIBUTION_AUTO_CONFIRMED y no envía correo', function () {
    $distribution = wd20auEvaluate($this->s->plainCarrierReception(), $this->s->subgestorLogistics);

    $log = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_AUTO_CONFIRMED')->sole();
    expect($log->metadata['weight_distribution_id'])->toBe($distribution->id)
        ->and($log->user_id)->toBe($this->s->subgestorLogistics->id);

    Notification::assertNothingSent();
});

test('spec 020 R2: si el motor no puede confirmar, no queda ninguna distribución a medias', function () {
    $workflow = Workflow::resolveFor('WEIGHT_DISTRIBUTION', null);
    WorkflowTransition::query()->where('workflow_version_id', $workflow->current_version_id)->delete();

    expect(fn () => wd20auEvaluate($this->s->plainCarrierReception()))->toThrow(ValidationException::class)
        ->and(WeightDistribution::query()->count())->toBe(0)
        ->and(WeightDistributionLine::query()->count())->toBe(0);
});

test('spec 020 US3: PUT y confirm sobre una automática → 403 para su transportadora', function () {
    $distribution = wd20auEvaluate($this->s->plainCarrierReception());
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $distribution->carrier_organization_id);
    $key = array_key_first(WeightDistributionMatrix::for($distribution)->cells());

    $this->actingAs($carrier)->getJson("/api/admin/weight-distributions/{$distribution->uuid}")->assertOk();
    $this->actingAs($carrier)->putJson("/api/admin/weight-distributions/{$distribution->uuid}", [
        'expected_version' => $distribution->version, 'cells' => [$key => '1'],
    ])->assertForbidden();
    $this->actingAs($carrier)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/confirm", [
        'expected_version' => $distribution->version,
    ])->assertForbidden();
});
