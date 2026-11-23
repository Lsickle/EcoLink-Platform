<?php

use App\Http\Resources\ConciliationResource;
use App\Http\Resources\ConciliationRowResource;
use App\Models\Conciliation;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Policies\ConciliationPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ConciliationScenario;

// Spec 019 (research R3 y R4, H2; revisión de código hallazgo 5): la
// visibilidad tiene una sola definición del lado SQL
// (`ConciliationPolicy::applyVisibility()`/`partiesClause()`, usada por
// `Conciliation::scopeVisibleTo()` y `UnloadReceptionGroup::scopeVisibleTo()`)
// y un espejo en memoria (`ConciliationPolicy::view()`/`isPartyOrStaff()`).
// Este test cruza los tres sobre una matriz de actores × modos.

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
});

test('spec 019 R4 H2 (hallazgo 5): policy, scope de conciliaciones y scope de grupos coinciden para todo actor y modo', function () {
    $c = $this->c;
    $groups = [
        'bilateral PLATFORM' => $c->outOfToleranceGroup,
        'gestor externo (EXTERNAL)' => $c->externalGroup(),
        'misma organización' => $c->sameOrganizationGroup(),
    ];
    $conciliations = collect($groups)->map(fn (UnloadReceptionGroup $group) => $c->conciliation($group, singleParty: $group->id !== $c->outOfToleranceGroup->id, agreed: $group->id !== $c->outOfToleranceGroup->id ? '90.000' : null));

    /** @var array<string, User> $actors */
    $actors = [
        'carrierLogistics' => $c->carrierLogistics, 'carrierDriver' => $c->carrierDriver,
        'receiverAdmin' => $c->receiverAdmin, 'receiverDriver' => $c->receiverDriver,
        'strangerLogistics' => $c->strangerLogistics, 'staff' => $c->staff,
        'gestorDeReferencia' => actorWithSeededRoles(['LOGÍSTICA'], $groups['gestor externo (EXTERNAL)']->reception->receiving_organization_id),
        'sinOrganizacion' => User::factory()->create(['tenant_organization_id' => null]),
    ];

    $visibleByPolicy = [];

    foreach ($actors as $actorName => $actor) {
        foreach ($groups as $mode => $group) {
            $conciliation = $conciliations[$mode];
            $label = "{$actorName} / {$mode}";

            $policy = Gate::forUser($actor)->allows('view', $conciliation);
            $conciliationScope = Conciliation::query()->visibleTo($actor)->whereKey($conciliation->id)->exists();
            $groupScope = UnloadReceptionGroup::query()->visibleTo($actor)->whereKey($group->id)->exists();

            expect($conciliationScope)->toBe($policy, $label)
                ->and($groupScope)->toBe($policy, $label)
                ->and($actor->hasPermission(ConciliationPolicy::READ_PERMISSION) && ConciliationPolicy::isPartyOrStaff($actor, $conciliation))->toBe($policy, $label);

            $visibleByPolicy[$label] = $policy;
        }
    }

    // Ancla: la matriz no es trivialmente toda false o toda true.
    expect($visibleByPolicy)->toMatchArray([
        'carrierLogistics / bilateral PLATFORM' => true,
        'carrierLogistics / gestor externo (EXTERNAL)' => true,
        'carrierDriver / bilateral PLATFORM' => false,
        'receiverAdmin / bilateral PLATFORM' => true,
        'strangerLogistics / bilateral PLATFORM' => false,
        'staff / gestor externo (EXTERNAL)' => true,
        'gestorDeReferencia / gestor externo (EXTERNAL)' => false,
        'sinOrganizacion / bilateral PLATFORM' => false,
    ]);
});

test('spec 019 R4 H2 (hallazgo 7): las relaciones de los resources cargan reception.mode, así la policy en memoria ve a la receptora', function (string $resource) {
    $conciliation = $this->c->conciliation($this->c->outOfToleranceGroup);
    $loaded = Conciliation::query()->with($resource::RELATIONS)->findOrFail($conciliation->id);

    expect($loaded->reception->getAttributes())->toHaveKey('mode')
        ->and(ConciliationPolicy::isPartyOrStaff($this->c->receiverAdmin, $loaded))->toBeTrue();
})->with([
    'detalle' => ConciliationResource::class,
    'fila de la bandeja' => ConciliationRowResource::class,
]);
