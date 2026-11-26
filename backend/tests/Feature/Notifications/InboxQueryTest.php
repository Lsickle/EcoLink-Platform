<?php

use App\Models\InboxNotification;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Notifications\InboxQuery;
use Database\Seeders\NotificationEventSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;

// Spec 022 (T007, research R4; FR-008, FR-013, FR-016): alcance visible de la
// bandeja: del usuario, de su organización actual y con el permiso vigente.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
    $this->organization = Organization::factory()->create();
    $this->user = inboxUserWithPermission($this->organization, 'certificates.read');
});

test('spec 022 FR-008: ve y cuenta las suyas sin permiso o con permiso vigente', function () {
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id, 'permission_code' => null]);
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id, 'permission_code' => 'certificates.read']);
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id, 'permission_code' => 'certificates.manage']);

    expect(InboxQuery::visibleTo($this->user)->count())->toBe(2)
        ->and(InboxQuery::unreadCount($this->user))->toBe(2);
});

test('spec 022 FR-008: con el permiso retirado no se ve ni cuenta; al devolverlo, vuelve', function () {
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id, 'permission_code' => 'certificates.read']);
    $assignment = UserRole::query()->where('user_id', $this->user->id)->firstOrFail();

    $assignment->forceFill(['is_active' => false])->save();
    expect(InboxQuery::unreadCount($this->user))->toBe(0)
        ->and(InboxQuery::latest($this->user))->toHaveCount(0);

    $assignment->forceFill(['is_active' => true])->save();
    expect(InboxQuery::unreadCount($this->user))->toBe(1);

    RolePermission::query()->where('role_id', $assignment->role_id)->update(['expires_at' => now()->subMinute()]);
    expect(InboxQuery::unreadCount($this->user))->toBe(0);
});

test('spec 022 FR-008: al cambiar de organización no ve las de la anterior', function () {
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id]);

    $this->user->forceFill(['tenant_organization_id' => Organization::factory()->create()->id])->save();

    expect(InboxQuery::visibleTo($this->user->fresh())->count())->toBe(0);
});

test('spec 022 FR-016: nunca ve las de otro usuario', function () {
    $other = User::factory()->create(['tenant_organization_id' => $this->organization->id]);
    InboxNotification::factory()->for($other)->create(['tenant_organization_id' => $this->organization->id]);

    expect(InboxQuery::visibleTo($this->user)->count())->toBe(0);
});

test('spec 022 FR-013: el staff de EcoLink solo ve lo suyo', function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();
    $staff = User::factory()->create(['tenant_organization_id' => $platform->id]);
    InboxNotification::factory()->for($staff)->create(['tenant_organization_id' => $platform->id]);
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id]);

    expect(InboxQuery::visibleTo($staff)->pluck('user_id')->unique()->all())->toBe([$staff->id]);
});

test('spec 022 FR-009: no leídas excluye leídas y archivadas; las últimas son 10 no archivadas, recientes primero', function () {
    $attributes = ['tenant_organization_id' => $this->organization->id];
    InboxNotification::factory()->for($this->user)->read()->create($attributes);
    InboxNotification::factory()->for($this->user)->archived()->create([...$attributes, 'created_at' => now()->addMinute()]);
    foreach (range(1, 11) as $minutes) {
        InboxNotification::factory()->for($this->user)->unread()->create([...$attributes, 'created_at' => now()->subMinutes($minutes)]);
    }

    $latest = InboxQuery::latest($this->user);

    expect(InboxQuery::unreadCount($this->user))->toBe(11)
        ->and($latest)->toHaveCount(10)
        ->and($latest->whereNotNull('archived_at'))->toHaveCount(0)
        ->and($latest->map(fn ($n) => $n->created_at->getTimestamp())->all())->toBe($latest->map(fn ($n) => $n->created_at->getTimestamp())->sortDesc()->values()->all());
});

// Spec 022 (T022 H6): la bandeja y `hasPermission()` usan la misma
// subconsulta de permisos vigentes (RN-028); este dataset fija que coinciden.
dataset('inbox permission grants', [
    'vigente' => [fn () => null, true],
    'user_role inactivo' => [fn (User $user) => UserRole::query()->where('user_id', $user->id)->update(['is_active' => false]), false],
    'user_role vencido' => [fn (User $user) => UserRole::query()->where('user_id', $user->id)->update(['expires_at' => now()->subMinute()]), false],
    'user_role borrado' => [fn (User $user) => UserRole::query()->where('user_id', $user->id)->update(['deleted_at' => now()]), false],
    'user_role por vencer' => [fn (User $user) => UserRole::query()->where('user_id', $user->id)->update(['expires_at' => now()->addDay()]), true],
    'rol inactivo' => [fn (User $user) => Role::query()->whereKey(UserRole::query()->where('user_id', $user->id)->pluck('role_id'))->update(['is_active' => false]), false],
    'rol borrado' => [fn (User $user) => Role::query()->whereKey(UserRole::query()->where('user_id', $user->id)->pluck('role_id'))->update(['deleted_at' => now()]), false],
    'role_permission inactivo' => [fn (User $user) => RolePermission::query()->whereIn('role_id', UserRole::query()->where('user_id', $user->id)->pluck('role_id'))->update(['is_active' => false]), false],
    'role_permission vencido' => [fn (User $user) => RolePermission::query()->whereIn('role_id', UserRole::query()->where('user_id', $user->id)->pluck('role_id'))->update(['expires_at' => now()->subMinute()]), false],
    'role_permission borrado' => [fn (User $user) => RolePermission::query()->whereIn('role_id', UserRole::query()->where('user_id', $user->id)->pluck('role_id'))->update(['deleted_at' => now()]), false],
    'permiso inactivo' => [fn () => Permission::query()->where('code', 'certificates.read')->update(['is_active' => false]), false],
    'permiso borrado' => [fn () => Permission::query()->where('code', 'certificates.read')->update(['deleted_at' => now()]), false],
]);

test('spec 022 T022 H6: visibleTo coincide con hasPermission en cada eslabón de la cadena de permisos', function (Closure $mutate, bool $granted) {
    InboxNotification::factory()->for($this->user)->create(['tenant_organization_id' => $this->organization->id, 'permission_code' => 'certificates.read']);

    $mutate($this->user);
    $user = $this->user->fresh();

    expect($user->hasPermission('certificates.read'))->toBe($granted)
        ->and(InboxQuery::visibleTo($user)->count())->toBe($granted ? 1 : 0);
})->with('inbox permission grants');
