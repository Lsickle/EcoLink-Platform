<?php

use App\Models\Organization;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\TransportPersonnel;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US3, T031, FR-020, FR-022a, research R6, data-model §2): el
// ADMINISTRADOR del transportador liga una cuenta con el rol
// CONDUCTOR_AUXILIAR a una ficha de personal de su organización.

beforeEach(function () {
    // T066: sin las cuentas de tripulación que el escenario crea por defecto.
    $this->s = CollectionRouteScenario::make($this, crewAccounts: false);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    // T064 (aclaración 29): la cuenta es de la misma persona que la ficha.
    $this->conductor = tpulAccountFor($this->s->driver);
});

/**
 * T064 (aclaración 29): usuario con los roles indicados cuya persona es la de
 * la ficha (una cuenta por persona).
 *
 * @param  list<string>  $roles
 */
function tpulAccountFor(TransportPersonnel $personnel, array $roles = ['CONDUCTOR_AUXILIAR'], ?int $organizationId = null): User
{
    $user = actorWithSeededRoles($roles, $organizationId ?? $personnel->organization_id);
    $user->forceFill(['person_id' => $personnel->person_id])->save();

    return $user->fresh();
}

function tpulLink($test, TransportPersonnel $personnel, User $user, ?User $actor = null)
{
    return $test->actingAs($actor ?? $test->admin)->postJson("/api/admin/transport-personnel/{$personnel->id}/user", ['user_id' => $user->id]);
}

test('FR-022a: el ADMINISTRADOR liga un usuario existente con el rol; la ficha responde user {id, username, name} y queda el evento de seguridad', function () {
    $response = tpulLink($this, $this->s->driver, $this->conductor)->assertOk();

    expect($this->s->driver->fresh()->user_id)->toBe($this->conductor->id)
        ->and($response->json('transport_personnel.user.id'))->toBe($this->conductor->id)
        ->and($response->json('transport_personnel.user.username'))->toBe($this->conductor->username)
        ->and($response->json('transport_personnel.user.name'))->toBe($this->conductor->person->full_name)
        ->and(SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_LINKED')->where('user_id', $this->admin->id)->exists())->toBeTrue();

    $this->actingAs($this->admin)->getJson("/api/admin/transport-personnel/{$this->s->driver->id}")
        ->assertOk()
        ->assertJsonPath('transport_personnel.user.id', $this->conductor->id)
        ->assertJsonPath('transport_personnel.user.username', $this->conductor->username);

    $this->actingAs($this->admin)->getJson("/api/admin/transport-personnel/{$this->s->otherDriver->id}")
        ->assertOk()->assertJsonPath('transport_personnel.user', null);
});

test('FR-022a: un usuario recién invitado (pendiente de activar) con el rol también se liga', function () {
    $invited = tpulAccountFor($this->s->assistant);
    $invited->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación'])->id])->save();

    tpulLink($this, $this->s->assistant, $invited)->assertOk();

    expect($this->s->assistant->fresh()->user_id)->toBe($invited->id);
});

test('FR-022a: 422 si el usuario es de otra organización', function () {
    $stranger = tpulAccountFor($this->s->otherDriver, organizationId: $this->s->subgestor->id);

    tpulLink($this, $this->s->otherDriver, $stranger)->assertUnprocessable()->assertJsonValidationErrors('user_id');

    expect($this->s->otherDriver->fresh()->user_id)->toBeNull();
});

test('FR-022a: 422 si el usuario no tiene el rol CONDUCTOR_AUXILIAR (o lo tiene inactivo)', function () {
    $logistica = tpulAccountFor($this->s->otherDriver, ['LOGÍSTICA']);

    tpulLink($this, $this->s->otherDriver, $logistica)->assertUnprocessable()->assertJsonValidationErrors('user_id');

    $revoked = tpulAccountFor($this->s->assistant, ['CONDUCTOR_AUXILIAR', 'LOGÍSTICA']);
    $revoked->roles()->updateExistingPivot(Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->value('id'), ['is_active' => false]);

    tpulLink($this, $this->s->assistant, $revoked)->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

test('FR-022a: 422 si la ficha ya está ligada o si el usuario ya está ligado a otra ficha', function () {
    tpulLink($this, $this->s->driver, $this->conductor)->assertOk();
    // Las reglas de vínculo se evalúan antes que la de la persona (T064).
    $another = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);

    tpulLink($this, $this->s->driver, $another)->assertUnprocessable()->assertJsonValidationErrors('user_id');
    tpulLink($this, $this->s->assistant, $this->conductor)->assertUnprocessable()->assertJsonValidationErrors('user_id');

    expect($this->s->driver->fresh()->user_id)->toBe($this->conductor->id)
        ->and($this->s->assistant->fresh()->user_id)->toBeNull();
});

test('data-model §2: 422 si la ficha está inactiva o el usuario está suspendido', function () {
    $this->s->driver->forceFill(['is_active' => false])->save();
    tpulLink($this, $this->s->driver, $this->conductor)->assertUnprocessable();

    $suspended = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $suspended->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'SUSPENDED'], ['name' => 'Suspendido'])->id])->save();
    tpulLink($this, $this->s->assistant, $suspended)->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

test('FR-022a: LOGÍSTICA (sin transport_personnel.update) -> 403; ADMINISTRADOR de otra organización -> 403', function () {
    expect($this->s->gestorUser->hasPermission('transport_personnel.update'))->toBeFalse();

    tpulLink($this, $this->s->driver, $this->conductor, $this->s->gestorUser)->assertForbidden();
    $this->actingAs($this->s->gestorUser)->deleteJson("/api/admin/transport-personnel/{$this->s->driver->id}/user")->assertForbidden();

    $foreignAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id);
    tpulLink($this, $this->s->driver, $this->conductor, $foreignAdmin)->assertForbidden();

    expect($this->s->driver->fresh()->user_id)->toBeNull();
});

test('DELETE desliga la cuenta y deja el evento de seguridad', function () {
    tpulLink($this, $this->s->driver, $this->conductor)->assertOk();

    $this->actingAs($this->admin)->deleteJson("/api/admin/transport-personnel/{$this->s->driver->id}/user")
        ->assertOk()->assertJsonPath('transport_personnel.user', null);

    expect($this->s->driver->fresh()->user_id)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_UNLINKED')->exists())->toBeTrue();
});

test('el CRUD de fichas no liga cuentas: user_id en PUT se ignora', function () {
    $this->actingAs($this->admin)->putJson("/api/admin/transport-personnel/{$this->s->driver->id}", ['user_id' => $this->conductor->id])->assertOk();

    expect($this->s->driver->fresh()->user_id)->toBeNull();
});

test('data-model §2: revocar el rol CONDUCTOR_AUXILIAR al usuario desliga su ficha', function () {
    $user = $this->conductor;
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('code', 'OPERACIONES')->value('id'), 'is_active' => true]);
    tpulLink($this, $this->s->driver, $user)->assertOk();
    $role = Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->firstOrFail();

    $this->actingAs($this->admin)->postJson("/api/admin/users/{$user->id}/roles/{$role->id}/revoke")->assertOk();

    expect($this->s->driver->fresh()->user_id)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_UNLINKED')->exists())->toBeTrue();
});

test('revocar otro rol no desliga la ficha', function () {
    $user = $this->conductor;
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('code', 'OPERACIONES')->value('id'), 'is_active' => true]);
    tpulLink($this, $this->s->driver, $user)->assertOk();
    $role = Role::query()->where('code', 'OPERACIONES')->firstOrFail();

    $this->actingAs($this->admin)->postJson("/api/admin/users/{$user->id}/roles/{$role->id}/revoke")->assertOk();

    expect($this->s->driver->fresh()->user_id)->toBe($user->id);
});

test('GET /api/user incluye transport_personnel_id (o null)', function () {
    $this->actingAs($this->conductor)->getJson('/api/user')->assertOk()->assertJsonPath('user.transport_personnel_id', null);

    tpulLink($this, $this->s->driver, $this->conductor)->assertOk();

    $this->actingAs($this->conductor->fresh())->getJson('/api/user')->assertOk()->assertJsonPath('user.transport_personnel_id', $this->s->driver->id);
});

test('platform staff liga en cualquier organización, con las mismas validaciones', function () {
    $staff = $this->s->staffUser();

    tpulLink($this, $this->s->driver, $this->conductor, $staff)->assertOk();

    $stranger = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], Organization::factory()->create()->id);
    tpulLink($this, $this->s->assistant, $stranger, $staff)->assertUnprocessable()->assertJsonValidationErrors('user_id');
});

// --- T064 (aclaración 29, reemplaza el aviso de T049 / H3) -------------------

test('T064 (aclaración 29): ligar una cuenta de otra persona que la ficha -> 422 PERSON_MISMATCH, sin vínculo ni evento de éxito', function () {
    $otherPerson = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);

    $response = tpulLink($this, $this->s->driver, $otherPerson)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PERSON_MISMATCH')
        ->assertJsonValidationErrors('user_id');

    expect($response->json('errors.user_id.0'))->toContain('La cuenta pertenece a otra persona que la ficha')
        ->toContain($otherPerson->person->full_name)
        ->toContain($this->s->driver->person->full_name)
        ->and($this->s->driver->fresh()->user_id)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_LINKED')->exists())->toBeFalse();
});

test('T064 (aclaración 29): una cuenta sin persona tampoco se liga (PERSON_MISMATCH)', function () {
    $withoutPerson = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $withoutPerson->forceFill(['person_id' => null])->save();

    tpulLink($this, $this->s->driver, $withoutPerson->fresh())->assertUnprocessable()->assertJsonPath('code', 'PERSON_MISMATCH');

    expect($this->s->driver->fresh()->user_id)->toBeNull();
});

test('T064 (aclaración 29): la cuenta de la misma persona se liga, sin advertencias', function () {
    $response = tpulLink($this, $this->s->driver, $this->conductor)->assertOk();

    expect($response->json('warnings'))->toBe([])
        ->and($this->s->driver->fresh()->user_id)->toBe($this->conductor->id);

    $event = SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_LINKED')->sole();
    expect($event->metadata)->not->toHaveKey('person_mismatch');
});

// ---- Spec 014 (US6, T071): estado de la cuenta ligada en la ficha ----

test('T071: la ficha devuelve el estado de la cuenta ligada y si cuenta como activa para operar', function () {
    tpulLink($this, $this->s->driver, $this->conductor)->assertOk()
        ->assertJsonPath('transport_personnel.user.status', 'ACTIVE')
        ->assertJsonPath('transport_personnel.user.is_operational', true);

    $this->actingAs($this->admin)->getJson("/api/admin/transport-personnel/{$this->s->driver->id}")->assertOk()
        ->assertJsonPath('transport_personnel.user.status', 'ACTIVE')
        ->assertJsonPath('transport_personnel.user.is_operational', true);
});

test('T071 (aclaración 36): una cuenta pendiente de activar se muestra con su estado y no cuenta para operar', function () {
    $invited = tpulAccountFor($this->s->assistant);
    $invited->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación'])->id])->save();

    tpulLink($this, $this->s->assistant, $invited)->assertOk()
        ->assertJsonPath('transport_personnel.user.status', 'PENDING_ACTIVATION')
        ->assertJsonPath('transport_personnel.user.is_operational', false);
});

test('T071: misma regla que CollectionRouteCrew: sin el rol vigente la cuenta ligada deja de contar para operar', function () {
    tpulLink($this, $this->s->driver, $this->conductor)->assertOk();
    // Se desactiva el usuario (sigue ligado: el vínculo solo cae al revocar el rol).
    $this->conductor->forceFill(['is_active' => false])->save();

    $this->actingAs($this->admin)->getJson("/api/admin/transport-personnel/{$this->s->driver->id}")->assertOk()
        ->assertJsonPath('transport_personnel.user.id', $this->conductor->id)
        ->assertJsonPath('transport_personnel.user.is_operational', false);
});
