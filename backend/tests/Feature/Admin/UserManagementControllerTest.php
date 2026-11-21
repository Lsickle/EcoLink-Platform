<?php

use App\Models\BusinessRole;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\UserInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;

// CU-006 (Gestionar Usuarios) -- gateado por UserPolicy -> User::hasPermission()
// + aislamiento cross-tenant (hallazgo Crítico, especialista-seguridad 2026-07-13).
//
// Mecanismo de invitación (reemplaza el registro público, `password`/
// `password_confirmation`/`is_active_initial` eliminados de store(), ver
// UserManagementController): todo usuario nuevo nace PENDING_ACTIVATION.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'INACTIVE'], ['name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
});

function actingAsWithPermission(array $codes, ?int $tenantId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        // firstOrCreate: varios llamados en el mismo test piden el mismo
        // código (p. ej. 'users.deactivate' para dos admins distintos) --
        // `code` es UNIQUE, crear un Permission nuevo cada vez colisionaría.
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

function validUserPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Carlos',
        'last_name' => 'Perez',
        'document_type' => 'CC',
        'document_number' => '900111222',
        'username' => 'carlos.perez',
        'email' => 'carlos.perez@example.com',
        'role_ids' => [],
    ], $overrides);
}

test('index rechaza sin users.read (403) y permite con el permiso (200)', function () {
    $withoutPermission = User::factory()->create();
    $this->actingAs($withoutPermission)->getJson('/api/admin/users')->assertForbidden();

    $withPermission = actingAsWithPermission(['users.read']);
    $this->actingAs($withPermission)->getJson('/api/admin/users')->assertOk();
});

test('store crea usuario+persona, asigna roles y registra auditoría (users.create)', function () {
    $actor = actingAsWithPermission(['users.create']);
    $role = Role::factory()->create();

    $response = $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => [$role->id]]));

    $response->assertCreated()->assertJsonPath('user.username', 'carlos.perez');

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->person)->not->toBeNull()
        ->and($user->person->document_number)->toBe('900111222')
        ->and(UserRole::query()->where('user_id', $user->id)->where('role_id', $role->id)->exists())->toBeTrue();

    $log = SecurityLog::query()->where('event_type', 'USER_CREATED_BY_ADMIN')->first();
    expect($log)->not->toBeNull()->and($log->user_id)->toBe($actor->id);
});

// RN-181: mismo criterio anti-mayúsculas del resto de la capa de identidad --
// la validación `unique:` debe detectar el duplicado sin importar la
// capitalización del input y devolver 422 (validación de Laravel), nunca un
// 500 por violar el índice único case-insensitive de BD.
test('store detecta email ya existente sin importar la capitalización (case-insensitive, 422 no 500)', function () {
    $actor = actingAsWithPermission(['users.create']);
    $role = Role::factory()->create();
    User::factory()->create(['email' => 'carlos.perez@example.com']);

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['email' => 'CARLOS.PEREZ@EXAMPLE.COM', 'role_ids' => [$role->id]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

test('update detecta email ya existente sin importar la capitalización (case-insensitive, 422 no 500)', function () {
    User::factory()->create(['email' => 'existente@example.com']);
    $target = User::factory()->create();
    $actor = actingAsWithPermission(['users.update'], $target->tenant_organization_id);

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['email' => 'EXISTENTE@EXAMPLE.COM'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

// ---- Mecanismo de invitación (reemplaza el registro público) ----

test('store crea el usuario en PENDING_ACTIVATION, con una fila user_invitations y despacha UserInvitationNotification', function () {
    Notification::fake();

    $actor = actingAsWithPermission(['users.create']);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => [$role->id]]))
        ->assertCreated()
        ->assertJsonPath('user.status.code', 'PENDING_ACTIVATION');

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->status->code)->toBe('PENDING_ACTIVATION');

    $this->assertDatabaseHas('user_invitations', ['user_id' => $user->id]);

    Notification::assertSentTo($user, UserInvitationNotification::class);

    expect(SecurityLog::query()->where('event_type', 'USER_INVITED')->where('user_id', $actor->id)->exists())->toBeTrue();
});

test('resendInvitation reenvía la invitación, incrementa resend_count y registra auditoría', function () {
    Notification::fake();

    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();
    $target = User::factory()->create(['user_status_id' => $pending->id]);
    UserInvitation::issueFor($target);

    $actor = actingAsWithPermission(['users.create'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")->assertOk();

    $row = DB::table('user_invitations')->where('user_id', $target->id)->first();
    expect($row->resend_count)->toBe(1);

    Notification::assertSentTo($target, UserInvitationNotification::class);
    expect(SecurityLog::query()->where('event_type', 'INVITATION_RESENT')->exists())->toBeTrue();
});

test('resendInvitation devuelve 422 si el usuario ya está ACTIVE (nada que reenviar)', function () {
    $target = User::factory()->create();

    $actor = actingAsWithPermission(['users.create'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user');
});

// Hallazgo del /code-review de la spec 001 (2026-11-21): `accept()` solo
// activa a un usuario PENDING_ACTIVATION, así que reenviar a uno INACTIVE (u
// otro estado) mandaría un enlace inservible.
test('spec 001 resendInvitation devuelve 422 si el usuario no está PENDING_ACTIVATION y no emite invitación', function () {
    Notification::fake();

    $inactive = UserStatus::query()->where('code', 'INACTIVE')->firstOrFail();
    $target = User::factory()->create(['user_status_id' => $inactive->id, 'is_active' => false]);

    $actor = actingAsWithPermission(['users.create'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['user' => 'Solo se puede reenviar la invitación a un usuario pendiente de activación.']);

    expect(DB::table('user_invitations')->where('user_id', $target->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'INVITATION_RESENT')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('spec 001 FR-011 resendInvitation vuelve a dar 7 días y emite la invitación dentro de una transacción con el usuario bloqueado', function () {
    Notification::fake();

    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();
    $target = User::factory()->create(['user_status_id' => $pending->id]);
    UserInvitation::issueFor($target, null, 30);

    $actor = actingAsWithPermission(['users.create'], $target->tenant_organization_id);

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = ['sql' => strtolower($query->sql), 'level' => DB::transactionLevel()];
    });

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")->assertOk();

    $baseLevel = collect($statements)->min('level');
    $lockIndex = collect($statements)->search(fn ($s) => str_contains($s['sql'], 'from "users"') && str_contains($s['sql'], 'for update'));
    $upsertIndex = collect($statements)->search(fn ($s) => str_starts_with($s['sql'], 'insert into "user_invitations"'));

    expect($lockIndex)->not->toBeFalse()
        ->and($upsertIndex)->not->toBeFalse()
        ->and($lockIndex)->toBeLessThan($upsertIndex)
        ->and($statements[$lockIndex]['level'])->toBeGreaterThan($baseLevel)
        ->and($statements[$upsertIndex]['level'])->toBeGreaterThan($baseLevel);

    $row = DB::table('user_invitations')->where('user_id', $target->id)->first();
    expect(now()->parse($row->expires_at)->lessThan(now()->addDays(7)->addMinute()))->toBeTrue()
        ->and(now()->parse($row->expires_at)->greaterThan(now()->addDays(7)->subMinute()))->toBeTrue()
        ->and($row->resend_count)->toBe(1);
});

test('resendInvitation deniega (403) sobre un usuario de OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();
    $target = User::factory()->create(['tenant_organization_id' => $orgB->id, 'user_status_id' => $pending->id]);

    $actor = actingAsWithPermission(['users.create'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")->assertForbidden();
});

test('store sin users.create devuelve 403 y no crea nada', function () {
    $actor = User::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload())->assertForbidden();

    expect(User::query()->where('username', 'carlos.perez')->exists())->toBeFalse();
});

test('store exige al menos un rol (RN-027)', function () {
    $actor = actingAsWithPermission(['users.create']);

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => []]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role_ids');
});

test('show/update respetan users.read/users.update', function () {
    $target = User::factory()->create();

    $noPermission = User::factory()->create();
    $this->actingAs($noPermission)->getJson("/api/admin/users/{$target->id}")->assertForbidden();
    $this->actingAs($noPermission)->putJson("/api/admin/users/{$target->id}", ['email' => 'nuevo@example.com'])->assertForbidden();

    $reader = actingAsWithPermission(['users.read']);
    $this->actingAs($reader)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $editor = actingAsWithPermission(['users.update']);
    $this->actingAs($editor)->putJson("/api/admin/users/{$target->id}", ['email' => 'nuevo@example.com'])
        ->assertOk()
        ->assertJsonPath('user.email', 'nuevo@example.com');
});

test('activate respeta users.activate y deactivate respeta users.deactivate por separado (hallazgo Medio, mínimo privilegio)', function () {
    $target = User::factory()->create();
    $token = $target->createToken('device')->plainTextToken;
    expect(PersonalAccessToken::query()->count())->toBe(1);

    $noPermission = User::factory()->create();
    $this->actingAs($noPermission)->postJson("/api/admin/users/{$target->id}/deactivate")->assertForbidden();

    // users.activate NO alcanza para deactivate() -- permisos separados.
    $onlyActivate = actingAsWithPermission(['users.activate']);
    $this->actingAs($onlyActivate)->postJson("/api/admin/users/{$target->id}/deactivate")->assertForbidden();

    $deactivator = actingAsWithPermission(['users.deactivate']);
    $this->actingAs($deactivator)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();

    $target->refresh();
    expect($target->is_active)->toBeFalse()
        ->and($target->status->code)->toBe('INACTIVE')
        // CU-006.4 paso 5: revoca tokens activos al inactivar.
        ->and(PersonalAccessToken::query()->count())->toBe(0);

    $activator = actingAsWithPermission(['users.activate']);
    $this->actingAs($activator)->postJson("/api/admin/users/{$target->id}/activate")->assertOk();

    $target->refresh();
    expect($target->is_active)->toBeTrue()
        ->and($target->status->code)->toBe('ACTIVE');

    expect(SecurityLog::query()->where('event_type', 'USER_DEACTIVATED')->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'USER_ACTIVATED')->exists())->toBeTrue();
});

test('deactivate borra también las filas de sessions del usuario (hallazgo Alto, SESSION_DRIVER=database)', function () {
    $target = User::factory()->create();

    DB::table('sessions')->insert([
        'id' => 'sess-1',
        'user_id' => $target->id,
        'payload' => base64_encode('x'),
        'last_activity' => time(),
    ]);

    $actor = actingAsWithPermission(['users.deactivate']);
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();

    expect(DB::table('sessions')->where('user_id', $target->id)->exists())->toBeFalse();
});

// ---- Hallazgo Crítico (especialista-seguridad, 2026-07-13): aislamiento cross-tenant ----

test('store fija tenant_organization_id del actor, nunca del cliente', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.create'], $orgA->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        // un cliente malicioso intenta colarse en el tenant de otra organización.
        'tenant_organization_id' => $orgB->id,
    ]))->assertCreated();

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->tenant_organization_id)->toBe($orgA->id);
});

test('store rechaza role_ids que pertenecen a OTRO tenant (422) -- hallazgo Crítico, role smuggling cross-tenant', function () {
    // Hallazgo Crítico (especialista-seguridad, 2026-07-14):
    // UserProvisioningService::createPendingUser() solo validaba
    // `role_ids.*` con `exists:roles,id` (existencia global), sin
    // comprobar `Role::isAccessibleBy($actor)` -- un admin de un tenant
    // podía crear un usuario en su propio tenant y asignarle un rol
    // personalizado de OTRO tenant, obteniendo permisos efectivos de una
    // organización ajena.
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.create'], $orgA->id);
    $roleOtherTenant = Role::factory()->create(['tenant_organization_id' => $orgB->id]);

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => [$roleOtherTenant->id]]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role_ids');

    expect(User::query()->where('username', 'carlos.perez')->exists())->toBeFalse();
});

// ---- Gap de staging: alta del primer administrador de una organización cliente nueva ----
// (staff de la organización Plataforma, User::isPlatformStaff(), vía UserProvisioningService::createPendingUser())

test('store: platform staff crea un usuario con organization_id de un cliente -> tenant_organization_id queda en esa organización cliente', function () {
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);
    $clientOrg = Organization::factory()->create();

    $actor = actingAsWithPermission(['users.create'], $platformOrg->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        'organization_id' => $clientOrg->id,
    ]))->assertCreated();

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->tenant_organization_id)->toBe($clientOrg->id)
        ->and($user->tenant_organization_id)->not->toBe($platformOrg->id);
});

// Hallazgo A1 (especialista-seguridad, revisión de la spec 007): antes este
// caso se aceptaba (201) dejando el tenant del actor pero `organization_id`
// en la organización ajena; ahora se rechaza con 422 y no se crea nada.
test('A1: store -- admin de tenant normal (no platform staff) con organization_id de OTRA organización -> 422, no crea el usuario', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $actor = actingAsWithPermission(['users.create'], $orgA->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        'organization_id' => $orgB->id,
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors('organization_id');

    expect(User::query()->where('username', 'carlos.perez')->exists())->toBeFalse();
});

test('store: platform staff SIN organization_id -> tenant_organization_id sigue siendo el tenant del actor (Plataforma), sin cambios', function () {
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);

    $actor = actingAsWithPermission(['users.create'], $platformOrg->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
    ]))->assertCreated();

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->tenant_organization_id)->toBe($platformOrg->id);
});

test('index solo lista usuarios del mismo tenant que el actor', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $userA = User::factory()->create(['tenant_organization_id' => $orgA->id]);
    $userB = User::factory()->create(['tenant_organization_id' => $orgB->id]);

    $actor = actingAsWithPermission(['users.read'], $orgA->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/users')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($userA->id)
        ->and($ids)->not->toContain($userB->id);
});

test('show/update/activate/deactivate DENIEGAN (403) sobre un usuario de OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $targetOtherTenant = User::factory()->create(['tenant_organization_id' => $orgB->id]);

    $reader = actingAsWithPermission(['users.read'], $orgA->id);
    $this->actingAs($reader)->getJson("/api/admin/users/{$targetOtherTenant->id}")->assertForbidden();

    $editor = actingAsWithPermission(['users.update'], $orgA->id);
    $this->actingAs($editor)->putJson("/api/admin/users/{$targetOtherTenant->id}", ['email' => 'x@example.com'])->assertForbidden();

    $activator = actingAsWithPermission(['users.activate'], $orgA->id);
    $this->actingAs($activator)->postJson("/api/admin/users/{$targetOtherTenant->id}/activate")->assertForbidden();

    $deactivator = actingAsWithPermission(['users.deactivate'], $orgA->id);
    $this->actingAs($deactivator)->postJson("/api/admin/users/{$targetOtherTenant->id}/deactivate")->assertForbidden();
});

// ---- Hallazgo Alto (especialista-seguridad, 2026-07-13): último admin del tenant ----

test('deactivate bloquea la auto-desactivación cuando el actor es el único con users.deactivate en su tenant', function () {
    $orgA = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.deactivate'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$actor->id}/deactivate")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user');

    expect($actor->fresh()->is_active)->toBeTrue();
});

test('deactivate SÍ permite la acción cuando existe otro usuario activo con users.deactivate en el tenant', function () {
    $orgA = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.deactivate'], $orgA->id);
    $otherAdmin = actingAsWithPermission(['users.deactivate'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$otherAdmin->id}/deactivate")->assertOk();

    expect($otherAdmin->fresh()->is_active)->toBeFalse();
});

test('deactivate NO cuenta administradores de OTRO tenant como "otro admin disponible"', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $actor = actingAsWithPermission(['users.deactivate'], $orgA->id);
    actingAsWithPermission(['users.deactivate'], $orgB->id); // admin de OTRO tenant, no debe contar.

    $this->actingAs($actor)->postJson("/api/admin/users/{$actor->id}/deactivate")
        ->assertUnprocessable();
});

// ---- Lote de cierre de brecha con Figma (2026-07-14): filtros de index() ----

test('index filtra por search (nombre completo de person, email o username)', function () {
    $actor = actingAsWithPermission(['users.read']);

    $matchByName = User::factory()->create(['username' => 'aaa.zzz', 'email' => 'aaa@example.com']);
    $matchByName->person->update(['first_name' => 'Marcela', 'last_name' => 'Buscador']);

    $matchByEmail = User::factory()->create(['username' => 'bbb.zzz', 'email' => 'buscador@example.com']);
    $matchByUsername = User::factory()->create(['username' => 'buscador.ccc', 'email' => 'ccc@example.com']);
    $noise = User::factory()->create(['username' => 'ddd.eee', 'email' => 'ddd@example.com']);

    $response = $this->actingAs($actor)->getJson('/api/admin/users?search=buscador')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($matchByName->id)
        ->and($ids)->toContain($matchByEmail->id)
        ->and($ids)->toContain($matchByUsername->id)
        ->and($ids)->not->toContain($noise->id);
});

test('index filtra por status (código de UserStatus)', function () {
    $actor = actingAsWithPermission(['users.read']);

    $inactiveStatus = UserStatus::query()->where('code', 'INACTIVE')->firstOrFail();
    User::factory()->create(['username' => 'activo.status.test']);
    User::factory()->create(['username' => 'inactivo.status.test', 'user_status_id' => $inactiveStatus->id]);

    $response = $this->actingAs($actor)->getJson('/api/admin/users?status=INACTIVE')->assertOk();

    $usernames = collect($response->json('data'))->pluck('username');
    expect($usernames)->toContain('inactivo.status.test')->not->toContain('activo.status.test');
});

test('index filtra por role (código de rol, solo asignaciones ACTIVAS en user_roles)', function () {
    $actor = actingAsWithPermission(['users.read']);

    $role = Role::factory()->create(['code' => 'ROL_FILTRO_INDEX_TEST']);
    $withRole = User::factory()->create(['username' => 'con.rol.test']);
    UserRole::query()->create(['user_id' => $withRole->id, 'role_id' => $role->id, 'is_active' => true]);

    $withInactiveRole = User::factory()->create(['username' => 'con.rol.inactivo.test']);
    UserRole::query()->create(['user_id' => $withInactiveRole->id, 'role_id' => $role->id, 'is_active' => false]);

    User::factory()->create(['username' => 'sin.rol.test']);

    $response = $this->actingAs($actor)->getJson('/api/admin/users?role=ROL_FILTRO_INDEX_TEST')->assertOk();

    $usernames = collect($response->json('data'))->pluck('username');
    expect($usernames)->toContain('con.rol.test')
        ->not->toContain('con.rol.inactivo.test')
        ->not->toContain('sin.rol.test');
});

test('index ordena por sort/direction (whitelist: username, created_at) e ignora columnas fuera de la whitelist', function () {
    $actor = actingAsWithPermission(['users.read']);

    User::factory()->create(['username' => 'zzz.orden.test']);
    User::factory()->create(['username' => 'aaa.orden.test']);

    $asc = collect($this->actingAs($actor)->getJson('/api/admin/users?sort=username&direction=asc')->assertOk()->json('data'))->pluck('username')->values();
    expect($asc->first())->toBe('aaa.orden.test');

    $desc = collect($this->actingAs($actor)->getJson('/api/admin/users?sort=username&direction=desc')->assertOk()->json('data'))->pluck('username')->values();
    expect($desc->first())->toBe('zzz.orden.test');

    // columna fuera de la whitelist -- no debe fallar ni permitir SQL injection vía nombre de columna.
    $this->actingAs($actor)->getJson('/api/admin/users?sort=1)); DROP TABLE users; --')->assertOk();
});

test('index combina search + status + role a la vez', function () {
    $actor = actingAsWithPermission(['users.read']);
    $role = Role::factory()->create(['code' => 'ROL_COMBINADO_INDEX_TEST']);
    $inactiveStatus = UserStatus::query()->where('code', 'INACTIVE')->firstOrFail();

    $match = User::factory()->create(['username' => 'combinado.match', 'email' => 'combinado@example.com']);
    UserRole::query()->create(['user_id' => $match->id, 'role_id' => $role->id, 'is_active' => true]);

    $wrongStatus = User::factory()->create(['username' => 'combinado.wrongstatus', 'email' => 'combinado2@example.com', 'user_status_id' => $inactiveStatus->id]);
    UserRole::query()->create(['user_id' => $wrongStatus->id, 'role_id' => $role->id, 'is_active' => true]);

    User::factory()->create(['username' => 'combinado.wrongrole', 'email' => 'combinado3@example.com']);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/users?search=combinado&status=ACTIVE&role=ROL_COMBINADO_INDEX_TEST')
        ->assertOk();

    $usernames = collect($response->json('data'))->pluck('username');
    expect($usernames)->toContain('combinado.match')
        ->not->toContain('combinado.wrongstatus')
        ->not->toContain('combinado.wrongrole');
});

// ---- Lote de cierre de brecha con Figma: show() resuelve created_by/updated_by ----

test('show resuelve created_by/updated_by a {id, username} (paridad con RoleController::show())', function () {
    $creator = User::factory()->create(['username' => 'user_creador_test']);
    $target = User::factory()->create(['created_by' => $creator->id, 'updated_by' => $creator->id]);

    $actor = actingAsWithPermission(['users.read'], $target->tenant_organization_id);

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $response->assertJsonPath('user.created_by.id', $creator->id)
        ->assertJsonPath('user.created_by.username', 'user_creador_test')
        ->assertJsonPath('user.updated_by.id', $creator->id)
        ->assertJsonPath('user.updated_by.username', 'user_creador_test');
});

test('show resuelve organization.type a los nombres de business_roles ACTIVOS de la organización del usuario', function () {
    $organization = Organization::factory()->create();
    $target = User::factory()->create(['organization_id' => $organization->id]);

    $activeRole = BusinessRole::factory()->create(['name' => 'Gestor']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $activeRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);
    $revokedRole = BusinessRole::factory()->create(['name' => 'Subgestor']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $revokedRole->id, 'is_active' => false, 'assigned_at' => now(),
    ]);

    $actor = actingAsWithPermission(['users.read'], $target->tenant_organization_id);

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $response->assertJsonPath('user.organization.id', $organization->id)
        ->assertJsonPath('user.organization.type', ['Gestor']);
    expect($response->json('user.organization'))->not->toHaveKey('business_roles');
});

// Tipo de negocio PRIMARIO de la organización del usuario (2026-09-28): el
// frontend lo combina con el rol de sistema del usuario en la UI (ej.
// "Administrador - Generador"). Ver Organization::primaryBusinessRole().
test('show resuelve organization.primary_business_role al nombre del tipo primario de la organización', function () {
    $organization = Organization::factory()->create();
    $target = User::factory()->create(['organization_id' => $organization->id]);

    $primaryRole = BusinessRole::factory()->create(['name' => 'Generador', 'sort_order' => 1]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $primaryRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);
    $secondaryRole = BusinessRole::factory()->create(['name' => 'Transportador', 'sort_order' => 9]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $secondaryRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $actor = actingAsWithPermission(['users.read'], $target->tenant_organization_id);

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $response->assertJsonPath('user.organization.primary_business_role', 'Generador');
});

test('show resuelve organization.primary_business_role a null cuando la organización no tiene ningún business_role activo', function () {
    $organization = Organization::factory()->create();
    $target = User::factory()->create(['organization_id' => $organization->id]);

    $actor = actingAsWithPermission(['users.read'], $target->tenant_organization_id);

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $response->assertJsonPath('user.organization.primary_business_role', null);
});

test('show devuelve organization null cuando el usuario no tiene organización asignada', function () {
    $target = User::factory()->create(['organization_id' => null]);

    $actor = actingAsWithPermission(['users.read'], $target->tenant_organization_id);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->assertJsonPath('user.organization', null);
});

// Pedido explícito del usuario, 2026-08-11: un Subgestor/Gestor con
// relación ACTIVA hacia un Generador puede VER (no gestionar) al usuario
// de ese Generador -- ver User::hasActiveGeneratorRelationshipWith().
test('show permite a un Subgestor VER al usuario de un Generador con relación ACTIVA (antes 403)', function () {
    $subgestor = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.read'], $subgestor->id);
    $generator = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $generator->id, 'organization_id' => $generator->id]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->assertJsonPath('user.organization.can_view_organization', true);
});

test('show sigue DENEGANDO (403) sin relación activa entre los tenants', function () {
    $actor = actingAsWithPermission(['users.read']);
    $generator = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $generator->id, 'organization_id' => $generator->id]);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertForbidden();
});

test('show sigue DENEGANDO (403) si la relación fue REVOCADA', function () {
    $subgestor = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.read'], $subgestor->id);
    $generator = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $generator->id, 'organization_id' => $generator->id]);

    GeneratorSubgestorRelationship::factory()->revoked()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")->assertForbidden();
});

test('show NO expone can_view_organization=true para un actor del MISMO tenant que el usuario (sin relación, ni platform staff)', function () {
    $organization = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $organization->id, 'organization_id' => $organization->id]);
    $actor = actingAsWithPermission(['users.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->assertJsonPath('user.organization.can_view_organization', false);
});

// Hallazgo Medio (especialista-seguridad, 2026-08-11): fija el invariante
// "solo VER, nunca gestionar" -- una relación Subgestor-Generador ACTIVA
// (que SÍ habilita view(), ver arriba) NO debe filtrarse a ningún verbo de
// gestión. Sin este test, un futuro copy-paste de la excepción de view()
// a cualquiera de estos métodos de UserPolicy pasaría desapercibido.
test('una relación ACTIVA hacia el Generador NO habilita update/activate/deactivate/resendInvitation/resetPassword (siguen 403)', function () {
    $subgestor = Organization::factory()->create();
    $actor = actingAsWithPermission(
        ['users.update', 'users.activate', 'users.deactivate', 'users.create', 'users.reset-password'],
        $subgestor->id,
    );
    $generator = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $generator->id, 'organization_id' => $generator->id]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['phone' => '3000000000'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/resend-invitation")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertForbidden();
});

test('store fija created_by/updated_by del actor autenticado; update() actualiza updated_by (nunca created_by)', function () {
    $actor = actingAsWithPermission(['users.create', 'users.update']);
    $role = Role::factory()->create();

    $response = $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => [$role->id]]))->assertCreated();
    $user = User::query()->findOrFail($response->json('user.id'));

    expect($user->created_by)->toBe($actor->id)->and($user->updated_by)->toBe($actor->id);

    $otherActor = actingAsWithPermission(['users.update'], $actor->tenant_organization_id);
    $this->actingAs($otherActor)->putJson("/api/admin/users/{$user->id}", ['email' => 'actualizado@example.com'])->assertOk();

    expect($user->fresh()->updated_by)->toBe($otherActor->id)
        ->and($user->fresh()->created_by)->toBe($actor->id);
});

// ---- Lote de cierre de brecha con Figma: POST /admin/users/{user}/roles/{role}/revoke ----

test('revokeRole revoca un rol activo (dejando al menos uno restante) y registra auditoría', function () {
    $target = User::factory()->create();
    $roleA = Role::factory()->create();
    $roleB = Role::factory()->create();
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleA->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleB->id, 'is_active' => true]);

    $actor = actingAsWithPermission(['roles.assign'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleA->id}/revoke")->assertOk();

    expect(UserRole::query()->where('user_id', $target->id)->where('role_id', $roleA->id)->first()->is_active)->toBeFalse()
        ->and(UserRole::query()->where('user_id', $target->id)->where('role_id', $roleB->id)->first()->is_active)->toBeTrue();

    expect(SecurityLog::query()->where('event_type', 'ROLE_REVOKED')->exists())->toBeTrue();
});

test('revokeRole devuelve 422 si es el único rol activo del usuario (RN-027)', function () {
    $target = User::factory()->create();
    $onlyRole = Role::factory()->create();
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $onlyRole->id, 'is_active' => true]);

    $actor = actingAsWithPermission(['roles.assign'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$onlyRole->id}/revoke")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');

    expect(UserRole::query()->where('user_id', $target->id)->where('role_id', $onlyRole->id)->first()->is_active)->toBeTrue();
});

test('revokeRole aisla cross-tenant (422) cuando el USUARIO objetivo pertenece a OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $roleA = Role::factory()->create();
    $roleB = Role::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $orgB->id]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleA->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleB->id, 'is_active' => true]);

    $actor = actingAsWithPermission(['roles.assign'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleA->id}/revoke")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user');
});

test('revokeRole aisla cross-tenant (422) cuando el ROL pertenece a OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $roleOtherTenant = Role::factory()->create(['tenant_organization_id' => $orgB->id]);
    $target = User::factory()->create(['tenant_organization_id' => $orgA->id]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleOtherTenant->id, 'is_active' => true]);

    $actor = actingAsWithPermission(['roles.assign'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleOtherTenant->id}/revoke")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('role');
});

test('revokeRole sin roles.assign devuelve 403', function () {
    $target = User::factory()->create();
    $role = Role::factory()->create();
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $role->id, 'is_active' => true]);

    $actor = User::factory()->create(['tenant_organization_id' => $target->tenant_organization_id]);
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$role->id}/revoke")->assertForbidden();
});

// ---- Lote de cierre de brecha con Figma: POST /admin/users/{user}/reset-password ----

test('resetPassword dispara el mecanismo OTP hacia el correo del usuario OBJETIVO (no del admin) y registra auditoría distinta al autoservicio', function () {
    Notification::fake();

    $target = User::factory()->create(['email' => 'objetivo.reset@example.com']);
    $actor = actingAsWithPermission(['users.reset-password'], $target->tenant_organization_id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertOk();

    $row = DB::table('password_reset_tokens')->where('email', 'objetivo.reset@example.com')->first();
    expect($row)->not->toBeNull();

    Notification::assertSentTo($target, PasswordRecoveryCodeNotification::class);
    Notification::assertNotSentTo($actor, PasswordRecoveryCodeNotification::class);

    $log = SecurityLog::query()->where('event_type', 'PASSWORD_RESET_BY_ADMIN')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->metadata['target_user_id'])->toBe($target->id);
});

test('resetPassword aisla cross-tenant (403) sobre un usuario de OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $target = User::factory()->create(['tenant_organization_id' => $orgB->id]);
    $actor = actingAsWithPermission(['users.reset-password'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertForbidden();
});

test('resetPassword sin users.reset-password devuelve 403', function () {
    $target = User::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $target->tenant_organization_id]);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertForbidden();
});

// Hallazgo Medio (especialista-seguridad, 2026-07-14): sin rate limiting,
// un admin malicioso (o con sesión comprometida) podía spamear el buzón OTP
// de un usuario objetivo, o "grief-ear" un reset de autoservicio legítimo en
// curso -- ver AppServiceProvider::configureRateLimiting() (limiter
// 'admin-password-reset', mismo estilo que AuthRateLimitTest.php).

test('resetPassword aplica rate limiting (5/min por actor+usuario objetivo) -- hallazgo Medio', function () {
    Notification::fake();

    $target = User::factory()->create();
    $actor = actingAsWithPermission(['users.reset-password'], $target->tenant_organization_id);

    foreach (range(1, 5) as $i) {
        $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertOk();
    }

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertStatus(429);
});

test('resetPassword sigue permitiendo un usuario objetivo distinto tras agotar el balde de otro (clave por actor+objetivo)', function () {
    Notification::fake();

    $tenantId = Organization::factory()->create()->id;
    $actor = actingAsWithPermission(['users.reset-password'], $tenantId);
    $targetA = User::factory()->create(['tenant_organization_id' => $tenantId]);
    $targetB = User::factory()->create(['tenant_organization_id' => $tenantId]);

    foreach (range(1, 5) as $i) {
        $this->actingAs($actor)->postJson("/api/admin/users/{$targetA->id}/reset-password")->assertOk();
    }
    $this->actingAs($actor)->postJson("/api/admin/users/{$targetA->id}/reset-password")->assertStatus(429);

    // Mismo actor, usuario objetivo distinto -> balde independiente (clave actor+objetivo).
    $this->actingAs($actor)->postJson("/api/admin/users/{$targetB->id}/reset-password")->assertOk();
});

// ---- Lote de cierre de brecha con Figma: GET /admin/users/{user}/activity ----

test('activity devuelve varios tipos de evento relacionados al usuario objetivo, ordenados desc', function () {
    Notification::fake();

    $actor = actingAsWithPermission([
        'users.create', 'users.update', 'users.activate', 'users.deactivate',
        'users.reset-password', 'roles.assign', 'audit.read',
    ]);
    $roleA = Role::factory()->create();
    $roleB = Role::factory()->create();

    $created = $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload(['role_ids' => [$roleA->id]]))->assertCreated();
    $target = User::query()->findOrFail($created->json('user.id'));

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['email' => 'actividad@example.com'])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/activate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/reset-password")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/roles/{$roleB->id}/assign", ['user_id' => $target->id])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleA->id}/revoke")->assertOk();

    // ruido: evento de OTRO usuario -- no debe aparecer.
    $other = User::factory()->create(['tenant_organization_id' => $target->tenant_organization_id]);
    $this->actingAs($actor)->putJson("/api/admin/users/{$other->id}", ['email' => 'ruido@example.com'])->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}/activity")->assertOk();

    $events = collect($response->json('data'))->pluck('event_type');
    expect($events)->toContain('USER_CREATED_BY_ADMIN')
        ->and($events)->toContain('USER_INVITED')
        ->and($events)->toContain('USER_UPDATED_BY_ADMIN')
        ->and($events)->toContain('USER_DEACTIVATED')
        ->and($events)->toContain('USER_ACTIVATED')
        ->and($events)->toContain('PASSWORD_RESET_BY_ADMIN')
        ->and($events)->toContain('ROLE_ASSIGNED')
        ->and($events)->toContain('ROLE_REVOKED');

    $first = collect($response->json('data'))->first();
    expect($first)->toHaveKeys(['event_type', 'description', 'actor', 'created_at'])
        ->and($first['actor']['id'])->toBe($actor->id);
});

test('activity incluye INVITATION_ACCEPTED, filtrado por security_logs.user_id (no por metadata -- inconsistencia documentada)', function () {
    Notification::fake();

    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();
    $target = User::factory()->create(['user_status_id' => $pending->id]);
    $token = UserInvitation::issueFor($target);

    $this->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    $actor = actingAsWithPermission(['audit.read'], $target->tenant_organization_id);

    $response = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}/activity")->assertOk();

    expect(collect($response->json('data'))->pluck('event_type'))->toContain('INVITATION_ACCEPTED');
});

test('activity responde 403 sin permiso audit.read', function () {
    $target = User::factory()->create();
    $noPermission = User::factory()->create(['tenant_organization_id' => $target->tenant_organization_id]);

    $this->actingAs($noPermission)->getJson("/api/admin/users/{$target->id}/activity")->assertForbidden();
});

test('activity responde 422 (aislamiento cross-tenant) cuando el usuario pertenece a OTRO tenant', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $target = User::factory()->create(['tenant_organization_id' => $orgB->id]);
    $actor = actingAsWithPermission(['audit.read'], $orgA->id);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}/activity")->assertUnprocessable();
});

// ---- Fix 1 (especialista-seguridad, hallazgo Alto 2026-08-08): un platform
// staff que crea el primer admin de una organización cliente nueva (bajo ESE
// tenant) debe poder seguir viendo/gestionando ese usuario después -- antes
// UserPolicy/index() exigían isSameTenantAs() exacto sin excepción, dejando
// sin ningún camino de recuperación si la invitación por correo rebota o
// expira (TTL 7 días). Mismo patrón ya usado en
// RoleController::users()/activity() (Role::isAccessibleBy() con excepción
// isPlatformStaff()), pero aplicado directamente sobre el USUARIO objetivo
// (no un roster de terceros vía otro recurso) -- aquí SÍ se concede acceso
// completo cross-tenant al platform staff, sin el acotamiento adicional que
// RoleController::users() necesitó para el caso de rol GLOBAL.

// Nombre distinto a `userManagementPlatformStaffActor()` de InvitationRequestControllerTest.php
// -- las funciones de Pest son globales entre archivos, un mismo nombre
// colisiona (Fatal error: Cannot redeclare function).
function userManagementPlatformStaffActor(array $codes, ?Organization $platformOrg = null): User
{
    $platformOrg ??= Organization::factory()->create(['is_platform_tenant' => true]);

    return actingAsWithPermission($codes, $platformOrg->id);
}

test('index lista usuarios de TODOS los tenants cuando el actor es platform staff', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $userA = User::factory()->create(['tenant_organization_id' => $orgA->id]);
    $userB = User::factory()->create(['tenant_organization_id' => $orgB->id]);

    $actor = userManagementPlatformStaffActor(['users.read']);

    $response = $this->actingAs($actor)->getJson('/api/admin/users')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($userA->id)->toContain($userB->id);
});

test('show/update/resendInvitation/activate/deactivate/resetPassword SÍ permiten a platform staff gestionar un usuario de OTRO tenant', function () {
    // D-CER-04: exactamente una fila `is_platform_tenant=true` en todo el
    // sistema -- se crea UNA sola vez y se reutiliza en las 6 llamadas.
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);

    $clientOrg = Organization::factory()->create();
    $pending = UserStatus::query()->where('code', 'PENDING_ACTIVATION')->firstOrFail();
    $target = User::factory()->create(['tenant_organization_id' => $clientOrg->id, 'user_status_id' => $pending->id]);
    // Otro usuario activo del mismo tenant cliente con `users.deactivate`,
    // para satisfacer la guarda de "último admin" (independiente de este fix).
    actingAsWithPermission(['users.deactivate'], $clientOrg->id);

    $reader = userManagementPlatformStaffActor(['users.read'], $platformOrg);
    $this->actingAs($reader)->getJson("/api/admin/users/{$target->id}")->assertOk();

    $editor = userManagementPlatformStaffActor(['users.update'], $platformOrg);
    $this->actingAs($editor)->putJson("/api/admin/users/{$target->id}", ['email' => 'nuevo.platform@example.com'])->assertOk();

    $inviter = userManagementPlatformStaffActor(['users.create'], $platformOrg);
    $this->actingAs($inviter)->postJson("/api/admin/users/{$target->id}/resend-invitation")->assertOk();

    $activator = userManagementPlatformStaffActor(['users.activate'], $platformOrg);
    $this->actingAs($activator)->postJson("/api/admin/users/{$target->id}/activate")->assertOk();

    $resetter = userManagementPlatformStaffActor(['users.reset-password'], $platformOrg);
    $this->actingAs($resetter)->postJson("/api/admin/users/{$target->id}/reset-password")->assertOk();

    $deactivator = userManagementPlatformStaffActor(['users.deactivate'], $platformOrg);
    $this->actingAs($deactivator)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();
});

test('el aislamiento cross-tenant para un admin de tenant NORMAL (no platform staff) sigue intacto tras el Fix 1', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $targetOtherTenant = User::factory()->create(['tenant_organization_id' => $orgB->id]);

    $reader = actingAsWithPermission(['users.read'], $orgA->id);
    $this->actingAs($reader)->getJson("/api/admin/users/{$targetOtherTenant->id}")->assertForbidden();

    $response = $this->actingAs($reader)->getJson('/api/admin/users')->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->not->toContain($targetOtherTenant->id);
});

// ---- Fix 2 (especialista-seguridad, hallazgo Medio 2026-08-08): organization_id
// debe rechazar organizaciones SOFT-DELETED (destino inválido para un admin
// nuevo), pero SÍ aceptar una organización simplemente INACTIVA/SUSPENDIDA
// (decisión de negocio confirmada: is_active=false no es motivo de rechazo).

test('store rechaza organization_id de una organización SOFT-DELETED (422)', function () {
    $actor = actingAsWithPermission(['users.create']);
    $role = Role::factory()->create();
    $deletedOrg = Organization::factory()->create();
    $deletedOrg->delete();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        'organization_id' => $deletedOrg->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('organization_id');

    expect(User::query()->where('username', 'carlos.perez')->exists())->toBeFalse();
});

test('store SÍ acepta organization_id de una organización INACTIVA (is_active=false) pero no eliminada', function () {
    // Hallazgo A1 (spec 007): un admin que no es staff solo puede asociar a
    // su propia organización, así que el actor pertenece a la inactiva.
    $inactiveOrg = Organization::factory()->create(['is_active' => false]);
    $actor = actingAsWithPermission(['users.create'], $inactiveOrg->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        'organization_id' => $inactiveOrg->id,
    ]))->assertCreated();
});

test('update rechaza organization_id de una organización SOFT-DELETED (422)', function () {
    $target = User::factory()->create();
    $actor = actingAsWithPermission(['users.update'], $target->tenant_organization_id);
    $deletedOrg = Organization::factory()->create();
    $deletedOrg->delete();

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", [
        'organization_id' => $deletedOrg->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

// ---- Fix de consistencia (especialista-seguridad, seguimiento 2026-08-08):
// revokeRole()/activity() quedaron con el chequeo manual de isSameTenantAs()
// SIN la excepción isPlatformStaff() que sí recibieron show/update/activate/
// deactivate/resendInvitation/resetPassword en el Fix 1. No era una fuga
// (fallaban cerrado, denegaban de más) pero sí una inconsistencia: un
// platform staff no podía revocar un rol ni ver la actividad de un usuario
// de otro tenant, aunque sí podía verlo/editarlo/activarlo/desactivarlo.

test('revokeRole SÍ permite a platform staff revocar un rol de un usuario de OTRO tenant', function () {
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);
    $clientOrg = Organization::factory()->create();

    $roleA = Role::factory()->create();
    $roleB = Role::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $clientOrg->id]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleA->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleB->id, 'is_active' => true]);

    $actor = userManagementPlatformStaffActor(['roles.assign'], $platformOrg);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleA->id}/revoke")->assertOk();

    expect(UserRole::query()->where('user_id', $target->id)->where('role_id', $roleA->id)->first()->is_active)->toBeFalse();
});

test('revokeRole sigue bloqueando (422) a un admin de tenant NORMAL sobre un usuario de OTRO tenant, tras el fix', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $roleA = Role::factory()->create();
    $roleB = Role::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $orgB->id]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleA->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $target->id, 'role_id' => $roleB->id, 'is_active' => true]);

    $actor = actingAsWithPermission(['roles.assign'], $orgA->id);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/roles/{$roleA->id}/revoke")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user');

    expect(UserRole::query()->where('user_id', $target->id)->where('role_id', $roleA->id)->first()->is_active)->toBeTrue();
});

test('activity SÍ permite a platform staff ver la actividad de un usuario de OTRO tenant', function () {
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);
    $clientOrg = Organization::factory()->create();

    $target = User::factory()->create(['tenant_organization_id' => $clientOrg->id]);
    $editor = actingAsWithPermission(['users.update'], $clientOrg->id);
    $this->actingAs($editor)->putJson("/api/admin/users/{$target->id}", ['email' => 'actividad.staff@example.com'])->assertOk();

    $actor = userManagementPlatformStaffActor(['audit.read'], $platformOrg);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}/activity")
        ->assertOk()
        ->assertJsonPath('data.0.event_type', 'USER_UPDATED_BY_ADMIN');
});

test('activity sigue respondiendo 422 (aislamiento cross-tenant) para un admin de tenant NORMAL sobre un usuario de OTRO tenant, tras el fix', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    $target = User::factory()->create(['tenant_organization_id' => $orgB->id]);
    $actor = actingAsWithPermission(['audit.read'], $orgA->id);

    $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}/activity")->assertUnprocessable();
});

// ---- Hallazgo A1 (especialista-seguridad, revisión de la spec 007) ----
// Un admin de tenant (no staff) solo puede dejar `users.organization_id` en
// null o en SU PROPIA organización: apuntarlo a otra hacía que `me()`
// serializara la ficha completa de una organización ajena. La jerarquía
// matriz-hija va por `organizations.parent_organization_id` (RN-188), no por
// este campo. El staff de EcoLink conserva el comportamiento actual.

test('A1: update -- un admin de tenant no puede apuntar organization_id de otro usuario a otra organización (422)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $orgA->id, 'organization_id' => $orgA->id]);
    $actor = actingAsWithPermission(['users.update'], $orgA->id);

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['organization_id' => $orgB->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('organization_id');

    expect($target->fresh()->organization_id)->toBe($orgA->id);
});

test('A1: update -- un admin de tenant no puede apuntarse a sí mismo a otra organización (422)', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.update'], $orgA->id);
    $actor->forceFill(['organization_id' => null])->save();

    $this->actingAs($actor)->putJson("/api/admin/users/{$actor->id}", ['organization_id' => $orgB->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('organization_id');

    expect($actor->fresh()->organization_id)->toBeNull();
});

test('A1: update -- un admin de tenant sí puede dejar organization_id en su propia organización o en null', function (bool $own) {
    $orgA = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $orgA->id, 'organization_id' => $own ? null : $orgA->id]);
    $actor = actingAsWithPermission(['users.update'], $orgA->id);
    $value = $own ? $orgA->id : null;

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['organization_id' => $value])->assertOk();

    expect($target->fresh()->organization_id)->toBe($value);
})->with(['propia organización' => [true], 'null' => [false]]);

test('A1: update -- el staff de EcoLink puede fijar cualquier organization_id', function () {
    $platformOrg = Organization::factory()->create(['is_platform_tenant' => true]);
    $clientOrg = Organization::factory()->create();
    $target = User::factory()->create(['tenant_organization_id' => $platformOrg->id]);
    $actor = actingAsWithPermission(['users.update'], $platformOrg->id);

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['organization_id' => $clientOrg->id])->assertOk();

    expect($target->fresh()->organization_id)->toBe($clientOrg->id);
});

test('A1: store -- un admin de tenant sí puede crear con organization_id propio o null', function (bool $own) {
    $orgA = Organization::factory()->create();
    $actor = actingAsWithPermission(['users.create'], $orgA->id);
    $role = Role::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/users', validUserPayload([
        'role_ids' => [$role->id],
        'organization_id' => $own ? $orgA->id : null,
    ]))->assertCreated();

    $user = User::query()->where('username', 'carlos.perez')->firstOrFail();
    expect($user->organization_id)->toBe($own ? $orgA->id : null)
        ->and($user->tenant_organization_id)->toBe($orgA->id);
})->with(['propia organización' => [true], 'null' => [false]]);

// ---- Hallazgo A1, punto 3 (especialista-seguridad, revisión de la spec 007) ----
// Un Gestor/Subgestor con vínculo activo puede VER al usuario de un Generador,
// pero la organización de ese usuario viaja con el mismo recorte que
// `GET /api/admin/organizations/{id}` le da a ese actor
// (`LinkedGeneratorOrganizationPresenter`), no con la ficha completa.

const A1_RESTRICTED_ORGANIZATION_FIELDS = ['billing_email', 'risk_level', 'contract_expiration_date', 'observations'];

function a1GeneratorWithUser(): array
{
    $generator = Organization::factory()->create([
        'legal_name' => 'Generador A1 S.A.S.',
        'trade_name' => 'Generador A1',
        'billing_email' => 'facturas@generador-a1.example.com',
        'risk_level' => 'alto',
        'contract_expiration_date' => now()->addYear()->toDateString(),
        'observations' => 'Dato interno del Generador',
    ]);
    $role = BusinessRole::factory()->create(['name' => 'Generador A1 tipo']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $generator->id, 'business_role_id' => $role->id, 'is_active' => true, 'assigned_at' => now(),
    ]);
    $target = User::factory()->create(['tenant_organization_id' => $generator->id, 'organization_id' => $generator->id]);

    return [$generator, $target];
}

test('A1: show -- un Gestor/Subgestor vinculado recibe la organización recortada, con los campos que usa la pantalla', function () {
    [$generator, $target] = a1GeneratorWithUser();
    $subgestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);
    $actor = actingAsWithPermission(['users.read'], $subgestor->id);

    $organization = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('user.organization');

    foreach (A1_RESTRICTED_ORGANIZATION_FIELDS as $field) {
        expect($organization)->not->toHaveKey($field);
    }

    expect($organization)->toMatchArray([
        'id' => $generator->id,
        'legal_name' => 'Generador A1 S.A.S.',
        'trade_name' => 'Generador A1',
        'type' => ['Generador A1 tipo'],
        'primary_business_role' => 'Generador A1 tipo',
        'can_view_organization' => true,
    ]);
});

test('A1: show -- el mismo tenant y el staff siguen recibiendo la ficha completa', function (bool $staff) {
    [$generator, $target] = a1GeneratorWithUser();
    $tenantId = $staff
        ? Organization::factory()->create(['is_platform_tenant' => true])->id
        : $generator->id;
    $actor = actingAsWithPermission(['users.read'], $tenantId);

    $organization = $this->actingAs($actor)->getJson("/api/admin/users/{$target->id}")
        ->assertOk()
        ->json('user.organization');

    expect($organization)->toHaveKeys(A1_RESTRICTED_ORGANIZATION_FIELDS)
        ->and($organization['observations'])->toBe('Dato interno del Generador')
        ->and($organization['type'])->toBe(['Generador A1 tipo']);
})->with(['mismo tenant' => [false], 'staff' => [true]]);

// ---- Spec 001 FR-025 (research R10.3, T010): desactivar o cambiar el correo
// anula la invitación pendiente ----

/**
 * @return array{0: User, 1: string, 2: User}
 */
function s001PendingTargetWithInvitation(array $actorPermissions): array
{
    $organization = Organization::factory()->create();
    $target = User::factory()->create([
        'tenant_organization_id' => $organization->id,
        'user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id'),
    ]);
    $token = UserInvitation::issueFor($target);
    $actor = actingAsWithPermission($actorPermissions, $organization->id);

    return [$target, $token, $actor];
}

function s001AssertInvitationTokenRejected(object $test, string $token): void
{
    $test->postJson('/api/invitations/accept', [
        'token' => $token,
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertUnprocessable()->assertExactJson([
        'message' => 'Enlace de invitación inválido o expirado.',
        'errors' => ['token' => ['Enlace de invitación inválido o expirado.']],
    ]);
}

test('spec 001 FR-025 desactivar a un usuario con invitación pendiente borra su invitación y el token viejo recibe el error genérico', function () {
    Notification::fake();
    [$target, $token, $actor] = s001PendingTargetWithInvitation(['users.deactivate']);

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();

    expect(DB::table('user_invitations')->where('user_id', $target->id)->exists())->toBeFalse();

    auth()->forgetGuards();
    s001AssertInvitationTokenRejected($this, $token);
    expect($target->fresh()->status->code)->toBe('INACTIVE');
});

test('spec 001 FR-025 cambiarle el correo a un usuario pendiente borra la invitación vieja y el token viejo recibe el error genérico', function () {
    Notification::fake();
    [$target, $token, $actor] = s001PendingTargetWithInvitation(['users.update']);

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", ['email' => 'nuevo.correo@example.com'])->assertOk();

    expect(DB::table('user_invitations')->where('user_id', $target->id)->exists())->toBeFalse()
        ->and($target->fresh()->email)->toBe('nuevo.correo@example.com');

    auth()->forgetGuards();
    s001AssertInvitationTokenRejected($this, $token);
    expect($target->fresh()->status->code)->toBe('PENDING_ACTIVATION');
});

test('spec 001 FR-025 editar un usuario pendiente sin cambiarle el correo conserva su invitación', function (string $case) {
    Notification::fake();
    [$target, , $actor] = s001PendingTargetWithInvitation(['users.update']);

    $payload = $case === 'nombre' ? ['first_name' => 'Otro'] : ['email' => strtoupper($target->email)];

    $this->actingAs($actor)->putJson("/api/admin/users/{$target->id}", $payload)->assertOk();

    expect(DB::table('user_invitations')->where('user_id', $target->id)->exists())->toBeTrue();
})->with(['nombre', 'mismo correo con otra capitalización']);

test('spec 001 FR-025 H3 desactivar bloquea al usuario y luego borra la invitación, todo en una transacción (orden usuario → invitación)', function () {
    Notification::fake();
    [$target, , $actor] = s001PendingTargetWithInvitation(['users.deactivate']);

    $queries = new ArrayObject;
    $transactionStartedAt = null;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionBeginning::class, function () use ($queries, &$transactionStartedAt) {
        $transactionStartedAt ??= count($queries);
    });
    DB::listen(fn (Illuminate\Database\Events\QueryExecuted $query) => $queries->append(strtolower($query->sql)));

    $this->actingAs($actor)->postJson("/api/admin/users/{$target->id}/deactivate")->assertOk();

    $sqls = $queries->getArrayCopy();
    $userLock = collect($sqls)->search(fn (string $sql) => str_contains($sql, 'from "users"') && str_contains($sql, 'for update'));
    $statusSave = collect($sqls)->search(fn (string $sql) => str_starts_with($sql, 'update "users"') && str_contains($sql, '"user_status_id"'));
    $invitationDelete = collect($sqls)->search(fn (string $sql) => str_starts_with($sql, 'delete from "user_invitations"'));

    expect($userLock)->not->toBeFalse()
        ->and($transactionStartedAt)->not->toBeNull()
        ->and($transactionStartedAt)->toBeLessThanOrEqual($userLock)
        ->and($statusSave)->toBeGreaterThan($userLock)
        ->and($invitationDelete)->toBeGreaterThan($statusSave)
        ->and($target->fresh()->status->code)->toBe('INACTIVE');
});

// Spec 001 T044 (prueba en navegador, decisión del usuario 2026-11-21): un
// usuario pendiente de activación no es un administrador activo. No lo
// protege la guarda del "último administrador" (se puede desactivar aunque
// sea el único usuario de su organización) ni cuenta como cobertura para
// desactivar al último administrador ACTIVO.
test('spec 001 T044 un administrador pendiente se puede desactivar aunque sea el único de su organización', function () {
    $organization = Organization::factory()->create();
    $pending = actingAsWithPermission(['users.deactivate'], $organization->id);
    $pending->forceFill(['user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id')])->save();
    $staff = actingAsWithPermission(['users.deactivate'], Organization::factory()->create(['is_platform_tenant' => true])->id);

    $this->actingAs($staff)->postJson("/api/admin/users/{$pending->id}/deactivate")->assertOk();

    expect($pending->fresh()->status->code)->toBe('INACTIVE');
});

test('spec 001 T044 un administrador pendiente no cuenta como cobertura para desactivar al último administrador activo', function () {
    $organization = Organization::factory()->create();
    $active = actingAsWithPermission(['users.deactivate'], $organization->id);
    $pending = actingAsWithPermission(['users.deactivate'], $organization->id);
    $pending->forceFill(['user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id')])->save();
    $staff = actingAsWithPermission(['users.deactivate'], Organization::factory()->create(['is_platform_tenant' => true])->id);

    $this->actingAs($staff)->postJson("/api/admin/users/{$active->id}/deactivate")
        ->assertUnprocessable()
        ->assertJsonPath('errors.user.0', 'No se puede desactivar: dejaría a la organización sin ningún administrador activo.');

    expect($active->fresh()->status->code)->toBe('ACTIVE');
});
