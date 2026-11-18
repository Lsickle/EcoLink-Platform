<?php

use App\Models\Organization;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;

// Spec 017 (T017, research R4, data-model "Scopes nuevos"): el scope
// `WasteServiceRequest::awaitingDecisionBy()` es la regla de
// `pendingDeciderOrganizationId()` (spec 011 R2) llevada a SQL. Test de
// equivalencia: para cada organización, el scope devuelve exactamente las
// solicitudes cuyo decisor pendiente (regla PHP vigente) es esa organización.

beforeEach(function () {
    scrSeedCatalogs();
});

/** @param  list<Organization>  $organizations */
function sraAssertEquivalent(array $organizations): void
{
    $all = WasteServiceRequest::query()->get();

    foreach ($organizations as $organization) {
        $expected = $all->filter(fn (WasteServiceRequest $request) => $request->fresh()->pendingDeciderOrganizationId() === $organization->id)
            ->pluck('id')->sort()->values()->all();
        $actual = WasteServiceRequest::query()->awaitingDecisionBy($organization)->pluck('id')->sort()->values()->all();

        expect($actual)->toBe($expected, "organización {$organization->id}");
    }
}

test('spec 017 T017: sin cadena (directa), en revisión decide el Gestor; aprobada, borrador o INTERMEDIARY_APPROVED sin cadena, nadie', function () {
    $direct = scrScenario();
    $underReview = scrSubmitted($direct);
    scrForceStatus(scrSubmitted($direct), 'SUBMITTED');
    scrForceStatus(scrSubmitted($direct), 'APPROVED');
    scrForceStatus(scrSubmitted($direct), 'INTERMEDIARY_APPROVED');
    scrDraft($direct);

    expect(WasteServiceRequest::query()->awaitingDecisionBy($direct['gestor'])->count())->toBe(2)
        ->and(WasteServiceRequest::query()->awaitingDecisionBy($direct['gestor'])->pluck('id'))->toContain($underReview->id);
    sraAssertEquivalent([$direct['gestor'], $direct['generator']]);
});

test('spec 017 T017: cadena antes de la decisión intermedia decide el Subgestor; después, el Gestor', function () {
    $chain = scrScenario(chain: true);
    $before = scrSubmitted($chain);
    $after = scrForceStatus(scrSubmitted($chain), 'INTERMEDIARY_APPROVED');

    expect(WasteServiceRequest::query()->awaitingDecisionBy($chain['counterparty'])->pluck('id')->all())->toBe([$before->id])
        ->and(WasteServiceRequest::query()->awaitingDecisionBy($chain['gestor'])->pluck('id')->all())->toBe([$after->id]);
    sraAssertEquivalent([$chain['counterparty'], $chain['gestor'], $chain['generator']]);
});

test('spec 017 T017: totalmente delegada a la contraparte es un solo paso (decide el Subgestor; en INTERMEDIARY_APPROVED nadie); con un ítem reenviado vuelven los dos pasos', function () {
    $delegated = scrScenario(delegated: true);
    $oneStep = scrSubmitted($delegated);
    scrForceStatus(scrSubmitted($delegated), 'INTERMEDIARY_APPROVED');
    $mixed = scrForceStatus(scrSubmitted($delegated, ['items' => [
        scrStorePayload($delegated)['items'][0],
        scrExtraChainItem($delegated, delegated: false),
    ]]), 'INTERMEDIARY_APPROVED');

    expect(WasteServiceRequest::query()->awaitingDecisionBy($delegated['counterparty'])->pluck('id')->all())->toBe([$oneStep->id])
        ->and(WasteServiceRequest::query()->awaitingDecisionBy($delegated['gestor'])->pluck('id')->all())->toBe([$mixed->id]);
    sraAssertEquivalent([$delegated['counterparty'], $delegated['gestor']]);
});

test('spec 017 T017: filas viejas sin destinatario -- decide el único evaluador de sus ítems; con dos evaluadores, nadie', function () {
    $direct = scrScenario();
    $single = scrForceStatus(scrSubmitted($direct), 'SUBMITTED');
    $single->forceFill(['counterparty_organization_id' => null, 'gestor_organization_id' => null])->save();

    $otherGestor = scrOrganization('GESTOR');
    $twoEvaluators = scrForceStatus(scrSubmitted($direct), 'UNDER_REVIEW');
    $twoEvaluators->forceFill(['counterparty_organization_id' => null, 'gestor_organization_id' => null])->save();
    $secondItem = $twoEvaluators->items()->first()->replicate();
    $secondItem->forceFill([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'item_sequence' => 2,
        'waste_treatment_approval_id' => WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $otherGestor->id, 'waste_id' => $direct['waste']->id])->id,
    ])->save();

    expect(WasteServiceRequest::query()->awaitingDecisionBy($direct['gestor'])->pluck('id')->all())->toBe([$single->id]);
    sraAssertEquivalent([$direct['gestor'], $otherGestor]);
});

test('spec 017 T017: organización con doble perspectiva (Generador y Gestor) -- solo cuenta lo que decide como Gestor', function () {
    $direct = scrScenario();
    $dual = $direct['gestor'];
    scrSubmitted($direct);

    // El Gestor también es Generador: su propia solicitud a otro Gestor la decide el otro.
    $otherGestor = scrOrganization('GESTOR');
    $own = scrForceStatus(WasteServiceRequest::factory()->create([
        'organization_id' => $dual->id,
        'tenant_organization_id' => $dual->id,
        'counterparty_organization_id' => $otherGestor->id,
        'gestor_organization_id' => $otherGestor->id,
    ]), 'UNDER_REVIEW');

    expect(WasteServiceRequest::query()->awaitingDecisionBy($dual)->count())->toBe(1)
        ->and(WasteServiceRequest::query()->awaitingDecisionBy($otherGestor)->pluck('id')->all())->toBe([$own->id]);
    sraAssertEquivalent([$dual, $otherGestor]);
});
