<?php

use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\SecurityLog;
use App\Models\WasteTreatmentBalanceClosure;
use App\Services\ReceivedLots\ReceivedLotProvisioner;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;
use Tests\Support\UnloadReceptionScenario;
use Tests\Support\WeightDistributionScenario;

// Spec 028 (T006; contracts §1; FR-001 a FR-003, FR-016, FR-017; research
// R1): al cerrarse un descargue en plataforma, cada grupo recibe su manejo
// (sugerido Agrupado si intermedió un Subgestor, Por residuo si no) y sus
// lotes; el gestor receptor (Operaciones o Administrador) lo cambia y
// renombra mientras no haya movimiento; los demás no lo ven.

function s28PutHandling($test, $actor, ReceptionGroupHandling $handling, array $body)
{
    return $test->actingAs($actor)->putJson("/api/admin/reception-group-handlings/{$handling->id}", $body);
}

describe('al cerrar el descargue', function () {
    beforeEach(function () {
        Storage::fake('manifests');
        Storage::fake(config('filesystems.default'));
        $this->r = UnloadReceptionScenario::make($this);
        $this->m = $this->r->m;
    });

    test('spec 028 FR-001: sin Subgestor, Por residuo sugerido con un lote por residuo, en la misma transacción del cierre', function () {
        $reception = $this->r->loadAll()->unloadStop($this->m->unload);

        $handlings = ReceptionGroupHandling::query()->whereIn('unload_reception_group_id', $reception->groups()->pluck('id'))->get();

        expect($handlings)->toHaveCount($reception->groups()->count());

        foreach ($handlings as $handling) {
            $group = $handling->group;

            expect($handling->mode)->toBe('PER_WASTE')
                ->and($handling->suggested_mode)->toBe('PER_WASTE')
                ->and($handling->grouped_name)->toBeNull()
                ->and($handling->chosen_by)->toBeNull()
                ->and($handling->gestor_organization_id)->toBe($group->gestor_organization_id)
                ->and($handling->lots()->pluck('unload_reception_group_item_id')->sort()->values()->all())
                ->toBe($group->items()->pluck('id')->sort()->values()->all())
                ->and($handling->lots()->where('receiving_branch_id', $reception->receiving_branch_id)->where('treatment_id', $group->treatment_id)->count())
                ->toBe($group->items()->count());
        }
    });

    test('spec 028 FR-001 FR-002: con Subgestor, Agrupado sugerido con un solo lote y nombre propuesto', function () {
        $this->m->withChainFlow();
        $this->m->signBoth($this->m->collect($this->m->pickupC));
        ManifestLoadScenario::departAll($this, $this->m->s->subgestorUser, $this->m->pickupC);
        $reception = $this->r->unloadStop($this->m->chainUnload, $this->m->s->subgestorDriverUser);

        $group = $reception->groups()->with('treatment')->firstOrFail();
        $handling = ReceptionGroupHandling::query()->where('unload_reception_group_id', $group->id)->sole();

        expect($handling->mode)->toBe('GROUPED')
            ->and($handling->suggested_mode)->toBe('GROUPED')
            ->and($handling->grouped_name)->toBe("Agrupado {$group->treatment->name} · {$reception->manifestUnload->manifest_number}")
            ->and($handling->lots()->sole()->kind)->toBe('GROUPED')
            ->and($handling->lots()->sole()->unload_reception_group_item_id)->toBeNull();
    });
});

test('spec 028 FR-001: una recepción EXTERNAL no tiene lotes (la trata un tercero)', function () {
    $w = WeightDistributionScenario::make($this);
    $reception = $w->externalReception();

    expect(ReceivedLotProvisioner::provision($reception))->toBeEmpty()
        ->and(ReceptionGroupHandling::query()->count())->toBe(0);
});

describe('cambiar el manejo', function () {
    beforeEach(function () {
        $this->t = TreatmentScenario::make($this);
        $this->c = $this->t->c;
        $this->group = $this->c->direct['partial']->groups()->where('treatment_id', $this->c->treatmentA->id)->firstOrFail();
        $this->handling = ReceptionGroupHandling::query()->where('unload_reception_group_id', $this->group->id)->firstOrFail();
    });

    test('spec 028 contracts §1: la vista de la planta trae el manejo y los lotes de cada grupo', function () {
        $response = $this->actingAs($this->c->gestorOperations)->getJson("/api/admin/unload-receptions/{$this->c->direct['partial']->id}")->assertOk();
        $group = collect($response->json('reception.groups'))->firstWhere('id', $this->group->id);

        expect($group['handling']['id'])->toBe($this->handling->id)
            ->and($group['handling']['mode'])->toBe('PER_WASTE')
            ->and($group['handling']['suggested_mode'])->toBe('PER_WASTE')
            ->and($group['handling']['grouped_name'])->toBeNull()
            ->and($group['handling']['proposed_name'])->toBe("Agrupado {$this->c->treatmentA->name}")
            ->and($group['handling']['version'])->toBe(1)
            ->and($group['handling']['can_change'])->toBeTrue()
            ->and($group['handling']['locked_reason'])->toBeNull()
            ->and($group['handling']['lots'])->toHaveCount(1)
            ->and($group['handling']['lots'][0]['uuid'])->toBe($this->t->lots['w1Partial']->uuid)
            ->and($group['handling']['lots'][0]['kind'])->toBe('PER_WASTE')
            ->and($group['handling']['lots'][0]['name'])->toBe($this->c->direct['wastes'][1]->name)
            ->and(array_keys($group['handling']['lots'][0]))->toBe(['uuid', 'kind', 'name', 'unloaded_kg', 'conciliated_kg', 'treated_kg', 'certified_kg']);
    });

    test('spec 028 FR-001 FR-002 FR-017: Operaciones del gestor lo vuelve Agrupado con nombre; los lotes se recrean y queda auditado', function () {
        $old = $this->t->lots['w1Partial'];

        $response = s28PutHandling($this, $this->c->gestorOperations, $this->handling, [
            'expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => '  Agrupado Incineración lunes ',
        ])->assertOk();

        $handling = $this->handling->fresh();

        expect($response->json('data.mode'))->toBe('GROUPED')
            ->and($response->json('data.grouped_name'))->toBe('Agrupado Incineración lunes')
            ->and($response->json('data.version'))->toBe(2)
            ->and($handling->chosen_by)->toBe($this->c->gestorOperations->id)
            ->and($handling->chosen_at)->not->toBeNull()
            ->and(ReceivedLot::query()->whereKey($old->id)->exists())->toBeFalse()
            ->and($handling->lots()->sole()->kind)->toBe('GROUPED')
            ->and($response->json('data.lots.0.name'))->toBe('Agrupado Incineración lunes');

        $log = SecurityLog::query()->where('event_type', 'RECEPTION_GROUP_HANDLING_CHANGED')->sole();

        expect($log->metadata['reception_group_handling_id'])->toBe($this->handling->id)
            ->and($log->metadata['from_mode'])->toBe('PER_WASTE')
            ->and($log->metadata['to_mode'])->toBe('GROUPED');

        // Y de vuelta a Por residuo (sin nombre), por el Administrador.
        s28PutHandling($this, $this->c->gestorAdmin, $handling, ['expected_version' => 2, 'mode' => 'PER_WASTE'])->assertOk()
            ->assertJsonPath('data.mode', 'PER_WASTE')->assertJsonPath('data.grouped_name', null);

        expect($handling->fresh()->lots()->sole()->unload_reception_group_item_id)->toBe($old->unload_reception_group_item_id);
    });

    test('spec 028 FR-002: renombrar un agrupado sin cambiar el modo', function () {
        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => 'Uno'])->assertOk();
        $lotId = $this->handling->fresh()->lots()->sole()->id;

        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 2, 'mode' => 'GROUPED', 'grouped_name' => 'Dos'])->assertOk()
            ->assertJsonPath('data.grouped_name', 'Dos');

        expect($this->handling->fresh()->lots()->sole()->id)->toBe($lotId);
    });

    test('spec 028 contracts §1: Agrupado sin nombre → 422 NAME_REQUIRED; versión vieja → 409 HANDLING_CHANGED', function () {
        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => '   '])
            ->assertUnprocessable()->assertJsonPath('code', 'NAME_REQUIRED');
        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 1, 'mode' => 'GROUPED'])
            ->assertUnprocessable()->assertJsonPath('code', 'NAME_REQUIRED');
        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 7, 'mode' => 'GROUPED', 'grouped_name' => 'X'])
            ->assertConflict()->assertJsonPath('code', 'HANDLING_CHANGED');
        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 1, 'mode' => 'OTHER'])
            ->assertUnprocessable()->assertJsonValidationErrors('mode');
    });

    test('spec 028 FR-003 US1-3: con algo tratado o cerrado no cambia el modo (422 HANDLING_LOCKED) y la vista lo explica', function (string $movement) {
        $lot = $this->t->lots['w1Partial'];
        $execution = TreatmentScenario::finalizedExecutionFor($this->c, $lot, '10.000');

        if ($movement === 'closure') {
            WasteTreatmentBalanceClosure::factory()->create([
                'received_lot_id' => $lot->id, 'organization_id' => $this->c->gestor->id, 'quantity_kg' => '5.000', 'closed_by' => $this->c->gestorOperations->id,
            ]);
        }

        s28PutHandling($this, $this->c->gestorOperations, $this->handling, ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => 'X'])
            ->assertUnprocessable()->assertJsonPath('code', 'HANDLING_LOCKED');

        expect($this->handling->fresh()->mode)->toBe('PER_WASTE')
            ->and($execution->fresh())->not->toBeNull();

        $group = collect($this->actingAs($this->c->gestorOperations)->getJson("/api/admin/unload-receptions/{$this->c->direct['partial']->id}")
            ->assertOk()->json('reception.groups'))->firstWhere('id', $this->group->id);

        expect($group['handling']['can_change'])->toBeFalse()
            ->and($group['handling']['locked_reason'])->toBeString();
    })->with(['treatment', 'closure']);

    test('spec 028 FR-016 US1-4: otra organización e inexistente → 404 idéntico; sin permiso o sin rol → 403; staff → 403', function () {
        $body = ['expected_version' => 1, 'mode' => 'GROUPED', 'grouped_name' => 'X'];
        $missing = new ReceptionGroupHandling;
        $missing->id = 999999;

        $foreign = s28PutHandling($this, $this->c->gestor2Admin, $this->handling, $body)->assertNotFound();
        $none = s28PutHandling($this, $this->c->gestorOperations, $missing, $body)->assertNotFound();

        expect($foreign->json('message'))->toBe($none->json('message'));

        s28PutHandling($this, $this->c->generatorAdmin, $this->handling, $body)->assertNotFound();
        s28PutHandling($this, $this->c->gestorLogistics, $this->handling, $body)->assertForbidden();
        s28PutHandling($this, $this->c->gestorTechnician, $this->handling, $body)->assertForbidden();
        s28PutHandling($this, $this->c->staff, $this->handling, $body)->assertForbidden();

        expect($this->handling->fresh()->mode)->toBe('PER_WASTE');
    });
});
