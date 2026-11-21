<?php

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Notifications\UserInvitationNotification;
use App\Services\UserProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Spec 001 (T016, research R4, R10.1, R10.2; FR-010, FR-011, FR-012, FR-024):
// el administrador de un Generador nuevo de la carga masiva nace pendiente de
// activación, en el tenant del Generador (nunca en el del actor), con el
// correo normalizado y una invitación de 30 días. Prefijo `upia`.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    Role::query()->firstOrCreate(['code' => 'ADMINISTRADOR'], ['name' => 'Administrador', 'is_system' => true, 'is_active' => true]);
});

/** Actor NO staff: administrador de un Subgestor, con `users.read` para listar su tenant. */
function upiaNonStaffActor(): User
{
    $subgestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $subgestor->id, 'organization_id' => $subgestor->id]);
    $role = Role::factory()->create();
    $permission = Permission::query()->firstOrCreate(['code' => 'users.read'], [
        'name' => 'users.read', 'module' => 'users', 'action' => 'read', 'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
    ]);
    RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

/** @return array{generator_legal_name: string, generator_tax_id: string, registered_by: string} */
function upiaContext(): array
{
    return ['generator_legal_name' => 'Generador Nuevo S.A.S.', 'generator_tax_id' => '900111222', 'registered_by' => 'Subgestor Uno'];
}

function upiaCreate(User $actor, Organization $generator, string $email = 'Admin@Generador.Example.com', ?string $username = null): User
{
    return UserProvisioningService::createInvitedAdminForOrganization(
        $generator->id, 'Generador Nuevo S.A.S.', $email, $username, $actor, 30, upiaContext(),
    );
}

test('spec 001 FR-024 R10.1 con un actor no staff, el admin invitado queda en el tenant y la organización del Generador', function () {
    $actor = upiaNonStaffActor();
    $generator = Organization::factory()->create();

    $user = upiaCreate($actor, $generator);

    expect($user->tenant_organization_id)->toBe($generator->id)
        ->and($user->organization_id)->toBe($generator->id)
        ->and($user->tenant_organization_id)->not->toBe($actor->tenant_organization_id);
});

test('spec 001 FR-024 R10.1 el admin invitado no aparece en el listado de usuarios del tenant del actor', function () {
    $actor = upiaNonStaffActor();
    $generator = Organization::factory()->create();

    $user = upiaCreate($actor, $generator);

    $ids = collect($this->actingAs($actor)->getJson('/api/admin/users?per_page=100')->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($actor->id)
        ->and($ids)->not->toContain($user->id);
});

test('spec 001 FR-010 FR-012 el admin invitado nace PENDING_ACTIVATION, con rol ADMINISTRADOR y sin cambio de contraseña obligatorio', function () {
    $user = upiaCreate(upiaNonStaffActor(), Organization::factory()->create());

    expect($user->fresh()->status->code)->toBe('PENDING_ACTIVATION')
        ->and($user->roles()->where('code', 'ADMINISTRADOR')->exists())->toBeTrue()
        ->and((bool) $user->fresh()->must_change_password)->toBeFalse();
});

test('spec 001 R10.2 FR-013 el correo se guarda en minúsculas y sin espacios en users y people', function () {
    $user = upiaCreate(upiaNonStaffActor(), Organization::factory()->create(), '  Admin@Generador.Example.COM ');

    expect($user->fresh()->email)->toBe('admin@generador.example.com')
        ->and($user->person->fresh()->email)->toBe('admin@generador.example.com');
});

test('spec 001 FR-015 sin nombre de usuario se genera desde la razón social; con uno libre se usa tal cual', function () {
    $actor = upiaNonStaffActor();

    $generated = upiaCreate($actor, Organization::factory()->create(), 'a@generador.example.com');
    $explicit = upiaCreate($actor, Organization::factory()->create(), 'b@generador.example.com', 'admin.generador');

    expect($generated->username)->toBe('generador.nuevo.s.a.s')
        ->and($explicit->username)->toBe('admin.generador');
});

test('spec 001 FR-011 se emite una invitación de 30 días con el contexto del correo', function () {
    Notification::fake();
    $this->freezeTime();

    $user = upiaCreate(upiaNonStaffActor(), Organization::factory()->create());

    $invitation = DB::table('user_invitations')->where('user_id', $user->id)->first();

    expect($invitation)->not->toBeNull()
        ->and($invitation->token_lookup)->not->toBeNull()
        ->and(now()->parse($invitation->expires_at)->timestamp)->toBe(now()->addDays(30)->timestamp);

    Notification::assertSentTo($user, UserInvitationNotification::class);
});

test('spec 001 FR-012 aclaración 5 ya no existe el alta de admin activo con contraseña temporal', function () {
    expect(method_exists(UserProvisioningService::class, 'createActiveAdminForOrganization'))->toBeFalse();
});
