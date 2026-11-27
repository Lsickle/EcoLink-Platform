<?php

use App\Http\Controllers\Api\Admin\GeneratorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeneratorSubgestorRelationshipController;
use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\GeneratorRelationshipCreatedNotification;
use App\Notifications\WeightDistributionPendingNotification;
use App\Services\Notifications\InboxNotifier;
use App\Services\OrganizationNotifier;
use Illuminate\Support\Facades\Notification;

// Spec 023 (T013; research R5; FR-010–FR-012, Clarifications 5, 13 y 16):
// los roles elegidos filtran SOLO la bandeja de los avisos por permiso; el
// correo llega a los de siempre.

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
    $this->organization = Organization::factory()->create();
});

/** Usuario de `$organization` con exactamente los roles de sistema indicados (permisos reales del seeder). */
function nt23RoleUser(Organization $organization, array $roleCodes, array $attributes = []): User
{
    $user = User::factory()->create(['tenant_organization_id' => $organization->id, ...$attributes]);
    foreach ($roleCodes as $code) {
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }

    return $user;
}

function nt23RoleId(string $code): int
{
    return (int) Role::query()->where('code', $code)->value('id');
}

function nt23SetRoles(User $staff, string $eventCode, array $roleCodes): void
{
    $version = NotificationEvent::query()->where('code', $eventCode)->firstOrFail()->template->version;

    test()->actingAs($staff)->putJson("/api/admin/notification-events/{$eventCode}", [
        'expected_version' => $version,
        'role_ids' => array_map(nt23RoleId(...), $roleCodes),
    ])->assertOk();
}

function nt23Distribution(): WeightDistributionPendingNotification
{
    return new WeightDistributionPendingNotification(['uuid' => '4c1f2a7e-9b3d-4e8f-a1c2-5d6e7f8a9b0c', 'route_code' => 'RUTA-1-ABC']);
}

function nt23InboxUserIds(): array
{
    return InboxNotification::query()->orderBy('user_id')->pluck('user_id')->all();
}

test('spec 023 FR-010: sin roles elegidos lo ven todos los usuarios con el permiso, como hoy', function () {
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    $logistics = nt23RoleUser($this->organization, ['LOGÍSTICA']);

    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$admin->id, $logistics->id]);
});

test('spec 023 FR-010 FR-011: con roles elegidos la bandeja llega solo a quien tiene el rol Y el permiso; el correo a los de siempre', function () {
    Notification::fake();
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    $logistics = nt23RoleUser($this->organization, ['LOGÍSTICA']);
    // Tiene el rol elegido (CONDUCTOR_AUXILIAR) pero no el permiso: nunca lo ve.
    $driver = nt23RoleUser($this->organization, ['CONDUCTOR_AUXILIAR']);
    nt23SetRoles($this->staff, 'weight_distribution.pending', ['LOGÍSTICA', 'CONDUCTOR_AUXILIAR']);

    OrganizationNotifier::notify($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$logistics->id]);
    Notification::assertSentTo($admin, WeightDistributionPendingNotification::class);
    Notification::assertSentTo($logistics, WeightDistributionPendingNotification::class);
    Notification::assertNotSentTo($driver, WeightDistributionPendingNotification::class);
});

test('spec 023 FR-010 Clarification 13: si con los roles elegidos nadie cumple, lo ven todos los del permiso', function () {
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    nt23SetRoles($this->staff, 'weight_distribution.pending', ['LOGÍSTICA']);

    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$admin->id]);
});

test('spec 023 FR-010: un rol vencido, inactivo o borrado no cuenta para el filtro', function () {
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    $expired = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    UserRole::query()->create(['user_id' => $expired->id, 'role_id' => nt23RoleId('LOGÍSTICA'), 'is_active' => true, 'expires_at' => now()->subDay()]);
    $inactive = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    UserRole::query()->create(['user_id' => $inactive->id, 'role_id' => nt23RoleId('LOGÍSTICA'), 'is_active' => false]);
    $logistics = nt23RoleUser($this->organization, ['LOGÍSTICA']);
    nt23SetRoles($this->staff, 'weight_distribution.pending', ['LOGÍSTICA']);

    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$logistics->id]);

    // Si el único con el rol elegido lo pierde, vuelve a todos los del permiso.
    UserRole::query()->where('user_id', $logistics->id)->update(['deleted_at' => now()]);
    InboxNotification::query()->delete();
    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$admin->id, $expired->id, $inactive->id]);
});

test('spec 023 FR-010: los roles nunca amplían más allá del permiso ni de la organización', function () {
    $permissionId = Permission::query()->where('code', 'weight_distributions.manage')->value('id');
    RolePermission::query()->where('role_id', nt23RoleId('LOGÍSTICA'))->where('permission_id', $permissionId)->update(['is_active' => false]);
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    $logistics = nt23RoleUser($this->organization, ['LOGÍSTICA']);
    nt23RoleUser(Organization::factory()->create(), ['LOGÍSTICA', 'ADMINISTRADOR']);
    nt23SetRoles($this->staff, 'weight_distribution.pending', ['LOGÍSTICA']);

    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    expect(nt23InboxUserIds())->toBe([$admin->id])
        ->and(InboxNotification::query()->where('user_id', $logistics->id)->exists())->toBeFalse();
});

test('spec 023 FR-012: los avisos de destinatarios fijos no aceptan roles', function () {
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/crew.assigned', [
        'expected_version' => 1,
        'role_ids' => [nt23RoleId('LOGÍSTICA')],
    ])->assertUnprocessable()->assertJsonPath('code', 'RECIPIENTS_FIXED');

    // Una lista vacía en un aviso fijo no cambia nada y se acepta.
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/crew.assigned', ['expected_version' => 1, 'role_ids' => []])->assertOk();
});

test('spec 023 FR-010: un rol inexistente, inactivo o de una organización se rechaza', function () {
    $tenantRole = Role::factory()->create(['tenant_organization_id' => $this->organization->id]);
    $inactive = Role::factory()->create(['is_system' => true, 'is_active' => false]);

    foreach ([999999, $tenantRole->id, $inactive->id] as $roleId) {
        $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', [
            'expected_version' => 1,
            'role_ids' => [nt23RoleId('LOGÍSTICA'), $roleId],
        ])->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_ROLE')->assertJsonPath('role_ids', [$roleId]);
    }

    expect(NotificationEvent::query()->where('code', 'weight_distribution.pending')->firstOrFail()->template->roles()->count())->toBe(0);
});

test('spec 023 FR-013 FR-014: elegir roles crea versión con los roles, los muestra en el detalle y se audita', function () {
    $response = $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', [
        'expected_version' => 1,
        'role_ids' => [nt23RoleId('OPERACIONES'), nt23RoleId('LOGÍSTICA')],
    ])->assertOk()->assertJsonPath('data.template.version', 2);

    expect(collect($response->json('data.roles'))->pluck('code')->sort()->values()->all())->toBe(['LOGÍSTICA', 'OPERACIONES']);

    $template = NotificationEvent::query()->where('code', 'weight_distribution.pending')->firstOrFail()->template;
    expect($template->versions()->where('version', 2)->sole()->role_ids)->toBe(collect([nt23RoleId('OPERACIONES'), nt23RoleId('LOGÍSTICA')])->sort()->values()->all())
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_UPDATED')->sole()->metadata['changed'])->toBe(['role_ids']);

    // Los mismos roles en otro orden no son un cambio.
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', [
        'expected_version' => 2,
        'role_ids' => [nt23RoleId('LOGÍSTICA'), nt23RoleId('OPERACIONES')],
    ])->assertOk()->assertJsonPath('data.template.version', 2);
});

test('spec 023 FR-010 FR-011 (decisión 2026-11-26): el vínculo creado admite roles en la bandeja; el correo no cambia', function () {
    Notification::fake();
    scrSeedCatalogs();
    $generator = scrOrganization('GENERATOR');
    $gestor = scrOrganization('GESTOR');
    $subgestor = scrOrganization('SUBGESTOR');
    $actor = scrUser($gestor->id);
    $admin = scrUser($generator->id, 'ADMINISTRADOR');
    $operations = scrUser($generator->id, 'OPERACIONES');
    nt23SetRoles($this->staff, 'relationship.created', ['OPERACIONES']);

    GeneratorGestorRelationshipController::createOrReactivate($generator->id, $gestor->id, $actor);
    GeneratorSubgestorRelationshipController::createOrReactivate($generator->id, $subgestor->id, $actor);

    expect(InboxNotification::query()->where('user_id', $operations->id)->count())->toBe(2)
        ->and(InboxNotification::query()->where('user_id', $admin->id)->exists())->toBeFalse()
        ->and(InboxNotification::query()->pluck('permission_code')->sort()->values()->all())
        ->toBe(['generator_gestor_relationships.read', 'generator_subgestor_relationships.read']);
    Notification::assertSentTo($admin, GeneratorRelationshipCreatedNotification::class);
    Notification::assertSentTo($operations, GeneratorRelationshipCreatedNotification::class);
});

test('spec 023 FR-010 (revisión de código 1): un rol elegido que luego se desactiva no impide quitarlo ni cambiar los demás, y no se puede agregar', function () {
    $extra = Role::factory()->create(['is_system' => true, 'tenant_organization_id' => null, 'is_active' => true]);
    $logistics = nt23RoleId('LOGÍSTICA');
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', ['expected_version' => 1, 'role_ids' => [$logistics, $extra->id]])->assertOk();
    $extra->forceFill(['is_active' => false])->save();

    $detail = $this->actingAs($this->staff)->getJson('/api/admin/notification-events/weight_distribution.pending')->assertOk()->json('data.roles');
    expect(collect($detail)->firstWhere('id', $extra->id)['is_available'])->toBeFalse()
        ->and(collect($detail)->firstWhere('id', $logistics)['is_available'])->toBeTrue()
        ->and(collect($this->actingAs($this->staff)->getJson('/api/admin/notification-events/weight_distribution.pending')->json('data.available_roles'))->pluck('id'))->not->toContain($extra->id);

    // Conservar el inactivo y agregar uno válido: se permite.
    $operations = nt23RoleId('OPERACIONES');
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', ['expected_version' => 2, 'role_ids' => [$logistics, $extra->id, $operations]])->assertOk();
    // Quitar el inactivo: se permite.
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', ['expected_version' => 3, 'role_ids' => [$logistics]])->assertOk()
        ->assertJsonPath('data.roles.0.id', $logistics);
    // Volver a agregarlo: se rechaza.
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', ['expected_version' => 4, 'role_ids' => [$logistics, $extra->id]])
        ->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_ROLE')->assertJsonPath('role_ids', [$extra->id]);
});

test('spec 023 FR-010 (revisión de código 1): la entrega descarta un rol elegido que se desactivó', function () {
    $extra = Role::factory()->create(['is_system' => true, 'tenant_organization_id' => null, 'is_active' => true]);
    $permission = Permission::query()->where('code', 'weight_distributions.manage')->firstOrFail();
    RolePermission::query()->create(['role_id' => $extra->id, 'permission_id' => $permission->id, 'is_active' => true]);
    $admin = nt23RoleUser($this->organization, ['ADMINISTRADOR']);
    $withExtra = User::factory()->create(['tenant_organization_id' => $this->organization->id]);
    UserRole::query()->create(['user_id' => $withExtra->id, 'role_id' => $extra->id, 'is_active' => true]);
    UserRole::query()->create(['user_id' => $withExtra->id, 'role_id' => nt23RoleId('ADMINISTRADOR'), 'is_active' => true]);
    $this->actingAs($this->staff)->putJson('/api/admin/notification-events/weight_distribution.pending', ['expected_version' => 1, 'role_ids' => [$extra->id]])->assertOk();

    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());
    expect(nt23InboxUserIds())->toBe([$withExtra->id]);

    $extra->forceFill(['is_active' => false])->save();
    InboxNotification::query()->delete();
    InboxNotifier::deliverToOrganization($this->organization->id, 'weight_distributions.manage', nt23Distribution());

    // Sin el rol activo nadie cumple: todos los del permiso (Clarification 13).
    expect(nt23InboxUserIds())->toBe([$admin->id, $withExtra->id]);
});
