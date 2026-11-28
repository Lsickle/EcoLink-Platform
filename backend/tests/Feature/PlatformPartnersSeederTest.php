<?php

use App\Models\Organization;
use App\Models\User;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\PlatformPartnersSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Support\Facades\Hash;

// Pedido del usuario (2026-11-27): las cuentas de sus 3 socios de EcoLink,
// staff de la organización plataforma con el mismo rol ADMINISTRADOR que la
// suya, activas y con la contraseña de PLATFORM_PARTNERS_PASSWORD (sin
// cambio obligatorio, decisión del usuario).

beforeEach(function () {
    $this->seed(UserStatusSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    config([
        'app.platform_admin_password' => 'Clave-Admin-2026!',
        'app.platform_partners_password' => 'password',
    ]);
    $this->seed(PlatformAdminSeeder::class);
});

test('crea las 3 cuentas de los socios como ADMINISTRADOR activo del staff de EcoLink, con los mismos permisos que el admin', function () {
    $this->seed(PlatformPartnersSeeder::class);

    $admin = User::query()->where('email', PlatformAdminSeeder::ADMIN_EMAIL)->firstOrFail();
    $platformId = Organization::query()->where('is_platform_tenant', true)->value('id');

    foreach (PlatformPartnersSeeder::PARTNERS as $partner) {
        $user = User::query()->where('email', $partner['email'])->firstOrFail();

        expect($user->is_active)->toBeTrue()
            ->and($user->must_change_password)->toBeFalse()
            ->and($user->tenant_organization_id)->toBe($platformId)
            ->and($user->isPlatformStaff())->toBeTrue()
            ->and(Hash::check('password', $user->password_hash))->toBeTrue()
            ->and($user->person->first_name.' '.$user->person->last_name)->toBe($partner['first_name'].' '.$partner['last_name'])
            ->and(collect($user->effectivePermissionCodes())->sort()->values()->all())
            ->toBe(collect($admin->effectivePermissionCodes())->sort()->values()->all());
    }
});

test('es idempotente y no cambia la contraseña de una cuenta que ya existe', function () {
    $this->seed(PlatformPartnersSeeder::class);
    $user = User::query()->where('email', PlatformPartnersSeeder::PARTNERS[0]['email'])->firstOrFail();
    $user->forceFill(['password_hash' => Hash::make('Otra-Clave-Propia-1!')])->save();

    $this->seed(PlatformPartnersSeeder::class);

    expect(User::query()->whereIn('email', array_column(PlatformPartnersSeeder::PARTNERS, 'email'))->count())->toBe(3)
        ->and(Hash::check('Otra-Clave-Propia-1!', $user->fresh()->password_hash))->toBeTrue();
});

test('no corre en producción ni sin la variable de la contraseña', function () {
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => (new PlatformPartnersSeeder)->run())->toThrow(RuntimeException::class);

    app()->detectEnvironment(fn () => 'testing');
    config(['app.platform_partners_password' => null]);
    expect(fn () => (new PlatformPartnersSeeder)->run())->toThrow(UnexpectedValueException::class);
});
