<?php

use App\Models\MailNotification;
use App\Models\Permission;
use App\Models\Role;
use App\Models\UserRole;
use App\Policies\MailHistoryPolicy;
use Illuminate\Support\Facades\Gate;

// Spec 024 (T005; research R7; FR-013, RN-NOT-129/158/165/172): solo el staff
// ADMINISTRADOR de EcoLink consulta, reenvía y exporta el historial de
// correos; cualquier otro actor recibe 404.

beforeEach(fn () => nt23Seed());

test('spec 024 FR-013: los permisos propios solo los tiene ADMINISTRADOR', function (string $code) {
    $holders = Role::query()->whereHas('permissions', fn ($q) => $q->where('code', $code)->where('role_permissions.is_active', true))->pluck('code')->all();

    expect($holders)->toBe(['ADMINISTRADOR']);
})->with(['notifications.history.read', 'notifications.history.resend', 'notifications.history.export']);

test('spec 024 FR-013: el staff ADMINISTRADOR consulta, reenvía y exporta', function () {
    $staff = nt23Staff();
    $mail = MailNotification::factory()->create();

    expect(Gate::forUser($staff)->allows('viewAny', MailNotification::class))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('view', $mail))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('resend', $mail))->toBeTrue()
        ->and(Gate::forUser($staff)->allows('export', MailNotification::class))->toBeTrue();
});

test('spec 024 FR-013: el ADMINISTRADOR de una organización cliente recibe 404 aunque tenga los permisos', function () {
    $admin = nt23ClientAdmin();
    $mail = MailNotification::factory()->create(['organization_id' => $admin->tenant_organization_id]);

    expect($admin->hasPermission(MailHistoryPolicy::READ_PERMISSION))->toBeTrue()
        ->and(Gate::forUser($admin)->inspect('viewAny', MailNotification::class)->status())->toBe(404)
        ->and(Gate::forUser($admin)->inspect('view', $mail)->status())->toBe(404)
        ->and(Gate::forUser($admin)->inspect('resend', $mail)->status())->toBe(404)
        ->and(Gate::forUser($admin)->inspect('export', MailNotification::class)->status())->toBe(404);
});

test('spec 024 FR-013: el staff sin ADMINISTRADOR recibe 404', function () {
    $staff = nt23Staff(['LOGÍSTICA', 'OPERACIONES']);

    expect(Gate::forUser($staff)->inspect('viewAny', MailNotification::class)->status())->toBe(404);
});

test('spec 024 FR-013: el staff con solo lectura no reenvía ni exporta', function () {
    $staff = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', MailHistoryPolicy::READ_PERMISSION)->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $staff->id, 'role_id' => $role->id, 'is_active' => true]);
    $mail = MailNotification::factory()->create();

    expect(Gate::forUser($staff)->allows('view', $mail))->toBeTrue()
        ->and(Gate::forUser($staff)->inspect('resend', $mail)->status())->toBe(404)
        ->and(Gate::forUser($staff)->inspect('export', MailNotification::class)->status())->toBe(404);
});
