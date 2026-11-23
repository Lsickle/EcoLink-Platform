<?php

use App\Models\Conciliation;
use App\Models\File;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ConciliationWorkflowService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ConciliationScenario;

// Spec 019 (research R2 y R4, revisión de código hallazgos 1 y 2): quien tiene
// `conciliations.manage` por un rol propio que NO está en la transición
// OPEN -> AGREED del workflow de sistema no puede acordar; por eso tampoco
// abre, contrapropone ni registra una sola parte, y los `permissions` lo
// reflejan. Antes abría y contraproponía, y solo el aceptar daba 403.

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    $this->c = ConciliationScenario::make($this);
    $this->custom = carCustomManager($this->c->carrier);
});

/** Usuario con un rol propio de la organización con solo `conciliations.read` y `conciliations.manage`. */
function carCustomManager(Organization $organization): User
{
    $role = Role::factory()->create(['tenant_organization_id' => $organization->id, 'code' => 'CONCILIADOR_'.$organization->id, 'is_active' => true]);

    foreach (['conciliations.read', 'conciliations.manage'] as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }

    $user = User::factory()->create(['tenant_organization_id' => $organization->id]);
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id, 'is_active' => true]);

    return $user;
}

function carOpenPayload(int $groupId, bool $withEvidence = false): array
{
    return [
        'unload_reception_group_id' => $groupId,
        'quantity_kg' => '95.5',
        'reason' => 'Propuesta',
        ...($withEvidence ? ['evidence' => [UploadedFile::fake()->create('acta.pdf', 20, 'application/pdf')]] : []),
    ];
}

/** Abierta por la receptora: el turno es de la transportadora. */
function carAwaitingCarrier($test, ConciliationScenario $c): Conciliation
{
    $response = $test->actingAs($c->receiverLogistics)
        ->post('/api/admin/conciliations', carOpenPayload($c->outOfToleranceGroup->id), ['Accept' => 'application/json'])
        ->assertCreated();

    return Conciliation::query()->where('uuid', $response->json('data.uuid'))->sole();
}

test('spec 019 R2 (hallazgo 1): actorMayAgree resuelve los roles de OPEN -> AGREED del workflow de sistema', function () {
    expect($this->custom->hasPermission('conciliations.manage'))->toBeTrue()
        ->and(ConciliationWorkflowService::actorMayAgree($this->custom))->toBeFalse()
        ->and(ConciliationWorkflowService::actorMayAgree($this->c->carrierLogistics))->toBeTrue()
        ->and(ConciliationWorkflowService::actorMayAgree($this->c->receiverOperations))->toBeTrue()
        ->and(ConciliationWorkflowService::actorMayAgree($this->c->carrierAdmin))->toBeTrue();
});

test('spec 019 R4 (hallazgo 1): un rol propio con solo conciliations.manage no abre una bilateral (403, nada escrito)', function () {
    $this->actingAs($this->custom)
        ->post('/api/admin/conciliations', carOpenPayload($this->c->outOfToleranceGroup->id), ['Accept' => 'application/json'])
        ->assertForbidden();

    expect(Conciliation::query()->count())->toBe(0);
});

test('spec 019 R4 (hallazgo 1): tampoco contrapropone ni acepta en su turno (403, sin cambios)', function () {
    $conciliation = carAwaitingCarrier($this, $this->c);
    $pending = $conciliation->pendingProposal()->sole()->uuid;

    $this->actingAs($this->custom)->post("/api/admin/conciliations/{$conciliation->uuid}/counter", [
        'proposal_uuid' => $pending, 'quantity_kg' => '92', 'reason' => 'Otra',
    ], ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->custom)->postJson("/api/admin/conciliations/{$conciliation->uuid}/accept", ['proposal_uuid' => $pending])->assertForbidden();

    expect($conciliation->fresh()->version)->toBe(1)
        ->and($conciliation->proposals()->count())->toBe(1);
});

test('spec 019 FR-011 (hallazgo 1): tampoco registra una sola parte (403 antes de escribir evidencia)', function () {
    $group = $this->c->externalGroup();

    $this->actingAs($this->custom)
        ->post('/api/admin/conciliations', carOpenPayload($group->id, withEvidence: true), ['Accept' => 'application/json'])
        ->assertForbidden();

    expect(Conciliation::query()->count())->toBe(0)
        ->and(File::query()->where('entity_type', 'CONCILIATION_PROPOSAL')->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.default'))->allFiles())->toBe([]);
});

test('spec 019 contracts §1/§2/§4 (hallazgos 1 y 2): los permisos del rol propio salen en false; los de LOGÍSTICA en true', function () {
    $external = $this->c->externalGroup();

    foreach ([[$this->custom, false], [$this->c->carrierLogistics, true]] as [$actor, $expected]) {
        $this->actingAs($actor)->getJson("/api/admin/conciliations/groups/{$this->c->outOfToleranceGroup->id}")->assertOk()
            ->assertJsonPath('data.permissions.can_open', $expected)
            ->assertJsonPath('data.permissions.can_register_single_party', false);
        $this->actingAs($actor)->getJson("/api/admin/conciliations/groups/{$external->id}")->assertOk()
            ->assertJsonPath('data.permissions.can_open', false)
            ->assertJsonPath('data.permissions.can_register_single_party', $expected);

        $rows = collect($this->actingAs($actor)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertOk()->json('data'))->keyBy('group_id');
        expect($rows[$this->c->outOfToleranceGroup->id]['can_open'])->toBe($expected)
            ->and($rows[$this->c->outOfToleranceGroup->id]['can_register_single_party'])->toBeFalse()
            ->and($rows[$external->id]['can_open'])->toBeFalse()
            ->and($rows[$external->id]['can_register_single_party'])->toBe($expected);
    }

    $conciliation = carAwaitingCarrier($this, $this->c);

    foreach ([[$this->custom, false], [$this->c->carrierLogistics, true]] as [$actor, $expected]) {
        $this->actingAs($actor)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertOk()
            ->assertJsonPath('data.permissions.can_accept', $expected)
            ->assertJsonPath('data.permissions.can_counter', $expected);
    }
});

test('spec 019 contracts §1 (hallazgo 2): la fila de "Por conciliar" trae can_register_single_party para la sola parte', function () {
    $external = $this->c->externalGroup();
    $same = $this->c->sameOrganizationGroup();

    $rows = collect($this->actingAs($this->c->carrierLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertOk()->json('data'))->keyBy('group_id');

    expect($rows[$external->id])->toMatchArray(['mode' => 'SINGLE_PARTY', 'can_open' => false, 'can_register_single_party' => true])
        ->and($rows[$same->id])->toMatchArray(['mode' => 'SINGLE_PARTY', 'can_open' => false, 'can_register_single_party' => true])
        ->and($rows[$this->c->outOfToleranceGroup->id])->toMatchArray(['mode' => 'BILATERAL', 'can_open' => true, 'can_register_single_party' => false]);

    // La receptora ve la bilateral; nunca registra una sola parte.
    $receiverRows = collect($this->actingAs($this->c->receiverLogistics)->getJson('/api/admin/conciliations?tab=to_conciliate')->assertOk()->json('data'))->keyBy('group_id');
    expect($receiverRows[$this->c->outOfToleranceGroup->id])->toMatchArray(['can_open' => true, 'can_register_single_party' => false]);
});
