<?php

use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Permission;
use App\Models\Person;
use App\Models\SecurityLog;
use App\Models\TransportPersonnel;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\UserInvitationNotification;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US6, T065, aclaración 29, FR-022a): "Crear cuenta desde la
// ficha". El ADMINISTRADOR del transportador invita a la MISMA persona de la
// ficha: usuario PENDING_ACTIVATION con el rol CONDUCTOR_AUXILIAR, ya ligado,
// y el correo de invitación de siempre.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this, crewAccounts: false);
    $this->seed(UserStatusSeeder::class);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
});

function tpuiInvite($test, TransportPersonnel $personnel, array $body = [], ?User $actor = null)
{
    return $test->actingAs($actor ?? $test->admin)->postJson("/api/admin/transport-personnel/{$personnel->id}/user-invitation", $body);
}

test('T065: crea la cuenta de la persona de la ficha, pendiente de activar, con el rol, ligada, con invitación y evento de seguridad', function () {
    $person = $this->s->driver->person;

    $response = tpuiInvite($this, $this->s->driver, ['username' => 'pedro.conductor'])->assertCreated();

    $user = User::query()->where('username', 'pedro.conductor')->sole();

    expect($user->person_id)->toBe($person->id)
        ->and($user->email)->toBe(strtolower($person->email))
        ->and((int) $user->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and($user->status->code)->toBe('PENDING_ACTIVATION')
        ->and($user->hasRole('CONDUCTOR_AUXILIAR'))->toBeTrue()
        ->and($user->roles()->count())->toBe(1)
        ->and($this->s->driver->fresh()->user_id)->toBe($user->id)
        ->and($response->json('transport_personnel.user.id'))->toBe($user->id)
        ->and($response->json('transport_personnel.user.username'))->toBe('pedro.conductor')
        ->and($response->json('transport_personnel.user.name'))->toBe($person->full_name);

    Notification::assertSentTo($user, UserInvitationNotification::class);

    $event = SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_INVITED')->sole();
    expect($event->user_id)->toBe($this->admin->id)
        ->and($event->metadata['transport_personnel_id'])->toBe($this->s->driver->id)
        ->and($event->metadata['target_user_id'])->toBe($user->id);
});

test('T065: no crea otra persona (reutiliza la de la ficha)', function () {
    $before = Person::query()->count();

    tpuiInvite($this, $this->s->driver)->assertCreated();

    expect(Person::query()->count())->toBe($before);
});

test('T065: sin username lo genera a partir del correo', function () {
    $this->s->driver->person->forceFill(['email' => 'pedro.gomez@transportes.test'])->save();

    tpuiInvite($this, $this->s->driver)->assertCreated()->assertJsonPath('transport_personnel.user.username', 'pedro.gomez');
});

test('T065: si la persona no tiene correo, el correo del cuerpo es obligatorio y queda en la persona y en la cuenta', function () {
    $this->s->driver->person->forceFill(['email' => null])->save();

    tpuiInvite($this, $this->s->driver)->assertUnprocessable()->assertJsonValidationErrors('email');
    expect(User::query()->where('person_id', $this->s->driver->person_id)->exists())->toBeFalse();

    tpuiInvite($this, $this->s->driver, ['email' => '  Pedro.Nuevo@Transportes.TEST '])->assertCreated();

    $user = User::query()->where('person_id', $this->s->driver->person_id)->sole();
    expect($user->email)->toBe('pedro.nuevo@transportes.test')
        ->and($this->s->driver->person->fresh()->email)->toBe('pedro.nuevo@transportes.test');
});

test('T065: el correo del cuerpo respeta el único global de personas y usuarios', function () {
    $this->s->driver->person->forceFill(['email' => null])->save();
    Person::factory()->create(['email' => 'ocupado.persona@transportes.test']);
    $other = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);

    tpuiInvite($this, $this->s->driver, ['email' => 'ocupado.persona@transportes.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
    tpuiInvite($this, $this->s->driver, ['email' => strtoupper($other->email)])->assertUnprocessable()->assertJsonValidationErrors('email');
    tpuiInvite($this, $this->s->driver, ['email' => 'no-es-correo'])->assertUnprocessable()->assertJsonValidationErrors('email');

    expect($this->s->driver->fresh()->user_id)->toBeNull();
});

test('T065: si la persona ya tiene correo, se invita a ese correo; otro distinto en el cuerpo -> 422', function () {
    $this->s->driver->person->forceFill(['email' => 'pedro@transportes.test'])->save();

    tpuiInvite($this, $this->s->driver, ['email' => 'otro@transportes.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
    tpuiInvite($this, $this->s->driver, ['email' => 'PEDRO@transportes.test'])->assertCreated();

    expect(User::query()->where('person_id', $this->s->driver->person_id)->value('email'))->toBe('pedro@transportes.test');
});

test('T065: si el correo de la persona ya lo usa otra cuenta -> 422 email', function () {
    $this->s->driver->person->forceFill(['email' => 'compartido@transportes.test'])->save();
    $other = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);
    $other->forceFill(['email' => 'compartido@transportes.test'])->save();

    tpuiInvite($this, $this->s->driver)->assertUnprocessable()->assertJsonValidationErrors('email');
});

test('T065: username ocupado -> 422 username', function () {
    $taken = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);

    tpuiInvite($this, $this->s->driver, ['username' => $taken->username])->assertUnprocessable()->assertJsonValidationErrors('username');
});

test('T065: 422 si la ficha ya tiene cuenta, si la persona ya tiene usuario o si la ficha está inactiva; nada se crea', function () {
    $linked = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $linked->forceFill(['person_id' => $this->s->driver->person_id])->save();
    $this->s->driver->forceFill(['user_id' => $linked->id])->save();
    tpuiInvite($this, $this->s->driver)->assertUnprocessable()->assertJsonValidationErrors('transport_personnel');

    $existing = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);
    $existing->forceFill(['person_id' => $this->s->assistant->person_id])->save();
    tpuiInvite($this, $this->s->assistant)->assertUnprocessable()->assertJsonValidationErrors('transport_personnel');

    $this->s->otherDriver->forceFill(['is_active' => false])->save();
    tpuiInvite($this, $this->s->otherDriver)->assertUnprocessable()->assertJsonValidationErrors('transport_personnel');

    expect(User::query()->where('person_id', $this->s->otherDriver->person_id)->exists())->toBeFalse()
        ->and($this->s->assistant->fresh()->user_id)->toBeNull();
    Notification::assertNothingSent();
});

test('T065: LOGÍSTICA -> 403; ADMINISTRADOR de otra organización -> 403', function () {
    tpuiInvite($this, $this->s->driver, [], $this->s->gestorUser)->assertForbidden();
    tpuiInvite($this, $this->s->driver, [], actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id))->assertForbidden();

    expect($this->s->driver->fresh()->user_id)->toBeNull();
    Notification::assertNothingSent();
});

test('T065: el personal de EcoLink crea la cuenta en la organización de la ficha', function () {
    tpuiInvite($this, $this->s->subgestorDriver, [], $this->s->staffUser())->assertCreated();

    $user = User::query()->where('person_id', $this->s->subgestorDriver->person_id)->sole();
    expect((int) $user->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($this->s->subgestorDriver->fresh()->user_id)->toBe($user->id);
});

test('T065: la persona de la ficha de otra organización no se toca (aislamiento)', function () {
    $foreign = TransportPersonnel::factory()->create(['organization_id' => Organization::factory()->create()->id]);

    tpuiInvite($this, $foreign)->assertForbidden();
});

// --- Revisión de seguridad US6, M2 ----------------------------------------------

test('M2: si la persona de la ficha ya no tiene vínculo activo con la organización de la ficha -> 422, nada se crea', function () {
    OrganizationContact::query()
        ->where('contact_id', $this->s->driver->person_id)
        ->where('organization_id', $this->s->driver->organization_id)
        ->update(['is_active' => false]);

    tpuiInvite($this, $this->s->driver)->assertUnprocessable()->assertJsonValidationErrors('transport_personnel');

    expect(User::query()->where('person_id', $this->s->driver->person_id)->exists())->toBeFalse()
        ->and($this->s->driver->fresh()->user_id)->toBeNull();
    Notification::assertNothingSent();
});

test('M2: un vínculo activo con OTRA organización no basta', function () {
    OrganizationContact::query()->where('contact_id', $this->s->driver->person_id)->delete();
    OrganizationContact::query()->create([
        'contact_id' => $this->s->driver->person_id, 'organization_id' => $this->s->subgestor->id,
        'relationship_type' => 'Empleado', 'is_primary' => false, 'is_active' => true,
    ]);

    tpuiInvite($this, $this->s->driver)->assertUnprocessable()->assertJsonValidationErrors('transport_personnel');
});

test('M2: la respuesta trae el correo destino enmascarado y el evento guarda el correo y si se fijó en la persona', function () {
    $this->s->driver->person->forceFill(['email' => 'juan.perez@transportes.test'])->save();

    tpuiInvite($this, $this->s->driver)->assertCreated()->assertJsonPath('invited_email_masked', 'ju***@transportes.test');

    $event = SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_INVITED')->sole();
    expect($event->metadata['invited_email'])->toBe('juan.perez@transportes.test')
        ->and($event->metadata['person_email_set'])->toBeFalse();
});

test('M2: cuando la persona no tenía correo, el evento registra person_email_set true', function () {
    $this->s->assistant->person->forceFill(['email' => null])->save();

    tpuiInvite($this, $this->s->assistant, ['email' => 'a@transportes.test'])->assertCreated()->assertJsonPath('invited_email_masked', 'a***@transportes.test');

    $event = SecurityLog::query()->where('event_type', 'TRANSPORT_PERSONNEL_USER_INVITED')->sole();
    expect($event->metadata['invited_email'])->toBe('a@transportes.test')
        ->and($event->metadata['person_email_set'])->toBeTrue();
});

// --- Revisión de código, hallazgo 4 ------------------------------------------------

/** Usuario de la organización con un rol propio que solo tiene los permisos dados. */
function tpuiActorWithPermissions($test, array $codes): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $test->s->gestor->id]);
    $role = Role::factory()->create(['tenant_organization_id' => $test->s->gestor->id]);

    foreach ($codes as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor->fresh();
}

test('hallazgo 4: con transport_personnel.update pero sin users.create -> 403; nada se crea', function () {
    $actor = tpuiActorWithPermissions($this, ['transport_personnel.update']);

    tpuiInvite($this, $this->s->driver, [], $actor)->assertForbidden();

    expect(User::query()->where('person_id', $this->s->driver->person_id)->exists())->toBeFalse()
        ->and($this->s->driver->fresh()->user_id)->toBeNull();
    Notification::assertNothingSent();
});

test('hallazgo 4: con transport_personnel.update y users.create (la autorización del alta de usuarios) -> 201', function () {
    tpuiInvite($this, $this->s->driver, [], tpuiActorWithPermissions($this, ['transport_personnel.update', 'users.create']))->assertCreated();
});

test('hallazgo 4: si el actor no puede asignar el rol CONDUCTOR_AUXILIAR (rol de otra organización) -> 403; nada se crea', function () {
    Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->update(['tenant_organization_id' => $this->s->subgestor->id]);

    tpuiInvite($this, $this->s->driver)->assertForbidden();

    expect(User::query()->where('person_id', $this->s->driver->person_id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});
