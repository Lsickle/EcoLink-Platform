<?php

use App\Models\NotificationEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\UserRole;
use App\Policies\NotificationEventPolicy;
use Illuminate\Support\Facades\Gate;

// Spec 023 (T005; research R8; FR-016): solo el staff ADMINISTRADOR de
// EcoLink consulta y gestiona la bandeja; cualquier otro actor recibe 404.

beforeEach(fn () => nt23Seed());

test('spec 023 FR-016: los permisos propios solo los tiene ADMINISTRADOR', function () {
    $holders = fn (string $code) => Role::query()->whereHas('permissions', fn ($q) => $q->where('code', $code)->where('role_permissions.is_active', true))->pluck('code')->all();

    expect($holders('notifications.templates.read'))->toBe(['ADMINISTRADOR'])
        ->and($holders('notifications.templates.manage'))->toBe(['ADMINISTRADOR']);
});

test('spec 023 FR-016: el staff ADMINISTRADOR consulta y gestiona', function () {
    $staff = nt23Staff();
    $event = NotificationEvent::query()->firstOrFail();

    expect(Gate::forUser($staff)->allows('viewAny', NotificationEvent::class))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('view', $event))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('manage', $event))->toBeTrue();
});

test('spec 023 FR-016: el ADMINISTRADOR de una organización cliente no pasa y recibe 404', function () {
    $admin = nt23ClientAdmin();
    $event = NotificationEvent::query()->firstOrFail();

    $response = Gate::forUser($admin)->inspect('view', $event);

    expect($admin->hasPermission('notifications.templates.read'))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('viewAny', NotificationEvent::class))->toBeFalse()
        ->and($response->allowed())->toBeFalse()
        ->and($response->status())->toBe(404)
        ->and(Gate::forUser($admin)->inspect('manage', $event)->status())->toBe(404);
});

test('spec 023 FR-016: el staff sin ADMINISTRADOR no pasa', function () {
    $staff = nt23Staff(['LOGÍSTICA', 'OPERACIONES']);
    $event = NotificationEvent::query()->firstOrFail();

    expect(Gate::forUser($staff)->inspect('viewAny', NotificationEvent::class)->status())->toBe(404)
        ->and(Gate::forUser($staff)->inspect('manage', $event)->status())->toBe(404);
});

test('spec 023 FR-016: el staff con solo lectura consulta pero no gestiona', function () {
    $staff = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', NotificationEventPolicy::READ_PERMISSION)->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $staff->id, 'role_id' => $role->id, 'is_active' => true]);
    $event = NotificationEvent::query()->firstOrFail();

    expect(Gate::forUser($staff)->allows('view', $event))->toBeTrue()
        ->and(Gate::forUser($staff)->inspect('manage', $event)->status())->toBe(404);
});
