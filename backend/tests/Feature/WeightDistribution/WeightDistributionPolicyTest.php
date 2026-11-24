<?php

use App\Models\User;
use App\Models\WeightDistribution;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (research R3 y R8, T010): quién ve y quién gestiona una
// distribución. Ver: la transportadora con `weight_distributions.read`, la
// receptora con el permiso solo si la recepción es PLATFORM, y el staff.
// Gestionar: la transportadora activa, en modo SUBGESTOR, con `.manage`, un
// rol de la transición DRAFT -> CONFIRMED y la distribución en DRAFT. Lo
// invisible, 404 idéntico (denyAsNotFound); quien ve y no puede, 403.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = $this->s->distribution();
});

function wd20Manage(User $actor, WeightDistribution $distribution): ?int
{
    $response = Gate::forUser($actor)->inspect('manage', $distribution);

    return $response->allowed() ? null : ($response->status() ?? 403);
}

test('spec 020 R8: la transportadora (ADMINISTRADOR, LOGÍSTICA, OPERACIONES) ve y gestiona su borrador SUBGESTOR', function () {
    foreach ([$this->s->subgestorAdmin, $this->s->subgestorLogistics, $this->s->subgestorOperations] as $actor) {
        expect(Gate::forUser($actor)->allows('view', $this->distribution))->toBeTrue()
            ->and(wd20Manage($actor, $this->distribution))->toBeNull();
    }
});

test('spec 020 R8: CONDUCTOR_AUXILIAR de la transportadora no ve ni gestiona (403: es de la parte)', function () {
    expect(Gate::forUser($this->s->subgestorDriver)->allows('view', $this->distribution))->toBeFalse()
        ->and(wd20Manage($this->s->subgestorDriver, $this->distribution))->toBe(403);
});

test('spec 020 R8: la organización ajena no ve y recibe 404 al gestionar', function () {
    expect(Gate::forUser($this->s->strangerLogistics)->allows('view', $this->distribution))->toBeFalse()
        ->and(wd20Manage($this->s->strangerLogistics, $this->distribution))->toBe(404);
});

test('spec 020 R8: la receptora PLATFORM ve pero no gestiona (403)', function () {
    foreach ([$this->s->receiverLogistics, $this->s->receiverAdmin] as $actor) {
        expect(Gate::forUser($actor)->allows('view', $this->distribution))->toBeTrue()
            ->and(wd20Manage($actor, $this->distribution))->toBe(403);
    }
});

test('spec 020 R8: la receptora de una recepción EXTERNAL no ve (404)', function () {
    $external = $this->s->externalReception();
    $distribution = $this->s->distribution($external);
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);

    expect(Gate::forUser($reference)->allows('view', $distribution))->toBeFalse()
        ->and(wd20Manage($reference, $distribution))->toBe(404)
        ->and(Gate::forUser($this->s->subgestorLogistics)->allows('view', $distribution))->toBeTrue()
        ->and(wd20Manage($this->s->subgestorLogistics, $distribution))->toBeNull();
});

test('spec 020 R8: el staff ve y no gestiona (403)', function () {
    expect(Gate::forUser($this->s->staff)->allows('view', $this->distribution))->toBeTrue()
        ->and(wd20Manage($this->s->staff, $this->distribution))->toBe(403);
});

test('spec 020 R3: la distribución automática no la gestiona nadie, ni su transportadora', function () {
    $reception = $this->s->gestorPickupReception();
    $automatic = $this->s->distribution($reception, states: ['automatic', 'confirmed']);
    $automaticDraft = $this->s->distribution($this->s->plainCarrierReception(), states: ['automatic']);

    expect(Gate::forUser($this->s->receiverLogistics)->allows('view', $automatic))->toBeTrue()
        ->and(wd20Manage($this->s->receiverLogistics, $automatic))->toBe(403)
        ->and(wd20Manage(actorWithSeededRoles(['LOGÍSTICA'], $automaticDraft->carrier_organization_id), $automaticDraft))->toBe(403);
});

test('spec 020 FR-010: una distribución confirmada no se gestiona', function () {
    $confirmed = $this->s->distribution($this->s->plainCarrierReception(), states: ['confirmed']);
    $carrierLogistics = actorWithSeededRoles(['LOGÍSTICA'], $confirmed->carrier_organization_id);

    expect(Gate::forUser($carrierLogistics)->allows('view', $confirmed))->toBeTrue()
        ->and(wd20Manage($carrierLogistics, $confirmed))->toBe(403);
});

test('spec 020 R8: una organización inactiva no gestiona', function () {
    $this->s->subgestor->forceFill(['is_active' => false])->save();

    expect(wd20Manage($this->s->subgestorLogistics->fresh(), $this->distribution->fresh()))->toBe(403);
});

test('spec 020 R8: findVisibleOrFail responde el mismo 404 a un uuid ajeno, inexistente o mal formado', function () {
    expect(WeightDistribution::findVisibleOrFail($this->distribution->uuid, $this->s->subgestorLogistics)->id)->toBe($this->distribution->id);

    foreach ([$this->distribution->uuid, (string) Str::uuid(), 'no-es-un-uuid'] as $uuid) {
        try {
            WeightDistribution::findVisibleOrFail($uuid, $this->s->strangerLogistics);
            $this->fail('Debió responder 404.');
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(404)
                ->and($exception->getMessage())->toBe(WeightDistribution::NOT_FOUND_MESSAGE);
        }
    }
});

test('spec 020 R8: view (memoria) y visibleTo (SQL) coinciden para cada actor', function () {
    $external = $this->s->distribution($this->s->externalReception());
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);
    $distributions = WeightDistribution::query()->get();

    foreach ([
        $this->s->subgestorLogistics, $this->s->subgestorDriver, $this->s->receiverLogistics, $this->s->strangerLogistics,
        $this->s->staff, $reference, actorWithSeededRoles(['LOGÍSTICA']),
    ] as $actor) {
        $visible = WeightDistribution::query()->visibleTo($actor)->pluck('id')->sort()->values()->all();
        $allowed = $distributions->filter(fn (WeightDistribution $distribution) => Gate::forUser($actor)->allows('view', $distribution))
            ->pluck('id')->sort()->values()->all();

        expect($allowed)->toBe($visible);
    }
});
