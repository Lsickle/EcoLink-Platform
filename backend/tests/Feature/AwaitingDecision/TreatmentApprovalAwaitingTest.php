<?php

use App\Models\Organization;
use App\Models\WasteTreatmentApproval;
use App\Services\TreatmentApprovalPresenter;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T019, research R4, spec 008 FR-002/FR-003): el scope
// `WasteTreatmentApproval::awaitingTechnicalResponseBy()` cuenta las
// evaluaciones que esperan la respuesta técnica de la organización:
//   - Gestor evaluador: técnica en TECH_PENDING o TECH_UNDER_REVIEW;
//   - Subgestor (reenvío o delegación): su técnica pendiente, solo después de
//     la aprobación técnica del Gestor (`assertIntermediaryTechnicalOpen()`).
// Test de equivalencia contra esa regla en PHP (accesores del modelo).

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->gestor = CollectionRouteScenario::organization('GESTOR');
    $this->subgestor = CollectionRouteScenario::organization('SUBGESTOR');
    $this->otherGestor = CollectionRouteScenario::organization('GESTOR');
});

function taaApproval(Organization $gestor, string $technical, ?Organization $forwardedBy = null, ?string $intermediary = null, bool $delegated = false): WasteTreatmentApproval
{
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'technical_status' => $technical,
        'forwarded_by_organization_id' => $delegated ? null : $forwardedBy?->id,
        'delegated_by_organization_id' => $delegated ? $forwardedBy?->id : null,
    ]);

    if ($intermediary !== null) {
        $approval->forceFill(['intermediary_technical_status' => $intermediary])->save();
    }

    return $approval->fresh();
}

/** Regla PHP: el Gestor responde su técnica pendiente; el Subgestor, la suya después de la del Gestor. */
function taaAwaitsResponseFrom(WasteTreatmentApproval $approval, Organization $organization): bool
{
    $perspective = (new TreatmentApprovalPresenter)->perspectiveFor($approval, actorWithSeededRoles([], $organization->id));

    return match ($perspective) {
        TreatmentApprovalPresenter::PERSPECTIVE_GESTOR => in_array($approval->technical_status, ['PENDING', 'UNDER_REVIEW'], true),
        TreatmentApprovalPresenter::PERSPECTIVE_INTERMEDIARY => $approval->technical_status === 'APPROVED' && $approval->intermediary_technical_status === 'PENDING',
        default => false,
    };
}

/** @param  list<Organization>  $organizations */
function taaAssertEquivalent(array $organizations): void
{
    $all = WasteTreatmentApproval::query()->get();

    foreach ($organizations as $organization) {
        $expected = $all->filter(fn (WasteTreatmentApproval $approval) => taaAwaitsResponseFrom($approval, $organization))->pluck('id')->sort()->values()->all();
        $actual = WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($organization)->pluck('id')->sort()->values()->all();

        expect($actual)->toBe($expected, "organización {$organization->id}");
    }
}

test('spec 017 T019: el Gestor evaluador tiene por responder su técnica pendiente o en revisión; aprobada o rechazada, no', function () {
    $pending = taaApproval($this->gestor, 'PENDING');
    $underReview = taaApproval($this->gestor, 'UNDER_REVIEW');
    taaApproval($this->gestor, 'APPROVED');
    taaApproval($this->gestor, 'REJECTED');
    taaApproval($this->otherGestor, 'PENDING');

    expect(WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($this->gestor)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$pending->id, $underReview->id])->sort()->values()->all());
    taaAssertEquivalent([$this->gestor, $this->otherGestor, $this->subgestor]);
});

test('spec 017 T019 / spec 008: en la cadena el Subgestor responde después del Gestor -- antes le cuenta al Gestor, después al Subgestor', function () {
    $gestorFirst = taaApproval($this->gestor, 'PENDING', $this->subgestor);
    $subgestorTurn = taaApproval($this->gestor, 'APPROVED', $this->subgestor, 'PENDING');
    taaApproval($this->gestor, 'APPROVED', $this->subgestor, 'APPROVED');
    taaApproval($this->gestor, 'APPROVED', $this->subgestor, 'REJECTED');
    // Delegada: las dos técnicas nacen aprobadas, nadie responde.
    taaApproval($this->otherGestor, 'APPROVED', $this->subgestor, delegated: true);

    expect(WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($this->subgestor)->pluck('id')->all())->toBe([$subgestorTurn->id])
        ->and(WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($this->gestor)->pluck('id')->all())->toBe([$gestorFirst->id]);
    taaAssertEquivalent([$this->gestor, $this->otherGestor, $this->subgestor]);
});

test('spec 017 T036a: si falta un estado del catálogo, la rama del Subgestor no compara contra NULL (queda en 1 = 0)', function () {
    \App\Models\RespelStatus::query()->where('code', 'TECH_PENDING')->update(['code' => 'TECH_PENDING_RENOMBRADO']);

    $sql = WasteTreatmentApproval::query()->awaitingTechnicalResponseBy($this->subgestor)->toRawSql();

    expect($sql)->toContain('1 = 0')
        ->not->toContain('"intermediary_technical_status_id" is null');
});
