<?php

use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationSidebarModule;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\SidebarModule;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(function () {
    UserStatus::query()->create(['code' => 'ACTIVE', 'name' => 'Activo', 'is_system' => true, 'is_active' => true]);
});

/**
 * Mecanismo de invitación (reemplaza el registro público, `AuthController::
 * register()` eliminado -- ver InvitationControllerTest para los tests
 * propios de ese flujo): reemplaza el viejo helper `registrationPayload()` +
 * `postJson('/api/register', ...)` que usaban estos tests SOLO como forma de
 * levantar un usuario ACTIVE con contraseña conocida, no para probar
 * register() en sí. `UserFactory` ya siembra/usa el status `ACTIVE`
 * (firstOrCreate) y crea una `Person` asociada -- mismo resultado que el
 * register() eliminado, sin depender de un endpoint que ya no existe.
 */
function createActiveUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'username' => 'ana.gomez',
        'email' => 'ana.gomez@example.com',
        'password_hash' => 'Passw0rd123',
    ], $overrides));
}

test('mobile login (device_name) returns a bearer token that authenticates requests', function () {
    createActiveUser();

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $token = $login->json('token');
    expect($token)->not->toBeEmpty();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.username', 'ana.gomez')
        // Módulos de sidebar habilitados (2026-09-28): array vacío para un
        // usuario sin organización asociada -- ver
        // Organization::enabledSidebarModuleCodes().
        ->assertJsonPath('user.organization_enabled_sidebar_modules', []);
});

// Hallazgo `especialista-seguridad` sobre el FRONTEND (2026-07-13): GET
// /api/user solo exponía roles, no permisos -- el frontend no podía decidir
// qué ocultar en el menú de administración. `permissions` es la unión de
// códigos de permiso de todos los roles activos del usuario (mismo criterio
// que User::hasPermission()), vía User::effectivePermissionCodes().
test('GET /api/user expone permissions con la unión de códigos de los roles activos del usuario (ADMINISTRADOR)', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    createActiveUser();
    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();

    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $administrador->id, 'is_active' => true]);

    $expectedCodes = $administrador->permissions()->pluck('code')->sort()->values()->all();

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $response = $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk();

    expect($response->json('user.permissions'))
        ->toBeArray()
        ->and(collect($response->json('user.permissions'))->sort()->values()->all())
        ->toBe($expectedCodes);
});

test('GET /api/user expone permissions vacío para un usuario sin ningún rol', function () {
    createActiveUser();

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.permissions', []);
});

// Hallazgo Alto (especialista-seguridad, 2026-07-14, revisión del mecanismo
// de invitación): GET /api/user expone is_platform_staff -- el frontend lo
// necesita para ocultar la pantalla de solicitudes de invitación a admins
// que no son staff de la organización plataforma. Ver User::isPlatformStaff().
test('GET /api/user expone is_platform_staff=true cuando el tenant del usuario es la organización plataforma', function () {
    $platform = Organization::factory()->create(['is_platform_tenant' => true]);
    createActiveUser(['tenant_organization_id' => $platform->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.is_platform_staff', true);
});

test('GET /api/user expone is_platform_staff=false para un usuario sin tenant o de un tenant que no es plataforma', function () {
    createActiveUser();

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.is_platform_staff', false);
});

// Tipo de negocio PRIMARIO de la organización del actor (2026-09-28): el
// frontend lo combina con el rol de sistema del usuario en la UI (ej.
// "Administrador - Generador"). Ver Organization::primaryBusinessRole().
test('GET /api/user expone organization_primary_business_role con el nombre del tipo primario de la organización', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create(['name' => 'Generador', 'sort_order' => 1]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    createActiveUser(['tenant_organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_primary_business_role', 'Generador');
});

test('GET /api/user expone organization_primary_business_role=null cuando la organización no tiene ningún tipo de negocio activo', function () {
    $organization = Organization::factory()->create();
    createActiveUser(['tenant_organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_primary_business_role', null);
});

// Spec 007 (FR-006): el menú ordena las entradas de vínculos según el rol
// principal. Se compara por CÓDIGO (el nombre es editable), así que viaja
// junto al nombre que ya expone organization_primary_business_role.
test('FR-006 GET /api/user expone organization_primary_business_role_code con el código del tipo primario activo', function () {
    $organization = Organization::factory()->create();
    $secondary = BusinessRole::factory()->create(['code' => 'SPEC007_SECONDARY', 'sort_order' => 1]);
    $primary = BusinessRole::factory()->create(['code' => 'SPEC007_PRIMARY', 'sort_order' => 2]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $secondary->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $primary->id,
        'assigned_at' => now(),
        'is_active' => true,
        'is_primary_role' => true,
    ]);

    createActiveUser(['tenant_organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_primary_business_role_code', 'SPEC007_PRIMARY');
});

// Spec 007, hallazgo M1 (especialista-seguridad, T027): los datos de la
// organización que gobiernan el menú salen del TENANT del usuario -- la misma
// organización que usan el endpoint linked-organizations y las políticas --,
// no de `organization_id`.
test('FR-001 FR-006 GET /api/user calcula roles, rol principal y módulos desde tenant_organization_id', function () {
    $tenant = Organization::factory()->create();
    $other = Organization::factory()->create();
    $gestor = BusinessRole::factory()->create(['code' => 'SPEC007_GESTOR', 'name' => 'Gestor spec 007']);
    $generator = BusinessRole::factory()->create(['code' => 'SPEC007_GENERATOR']);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $tenant->id,
        'business_role_id' => $gestor->id,
        'assigned_at' => now(),
        'is_active' => true,
        'is_primary_role' => true,
    ]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $other->id,
        'business_role_id' => $generator->id,
        'assigned_at' => now(),
        'is_active' => true,
        'is_primary_role' => true,
    ]);
    OrganizationSidebarModule::query()->create([
        'organization_id' => $tenant->id,
        'sidebar_module_id' => SidebarModule::query()->where('code', 'RESIDUOS')->firstOrFail()->id,
        'is_enabled' => true,
        'enabled_at' => now(),
    ]);

    createActiveUser(['tenant_organization_id' => $tenant->id, 'organization_id' => $other->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_business_roles', ['SPEC007_GESTOR'])
        ->assertJsonPath('user.organization_primary_business_role', 'Gestor spec 007')
        ->assertJsonPath('user.organization_primary_business_role_code', 'SPEC007_GESTOR')
        ->assertJsonPath('user.organization_enabled_sidebar_modules', ['RESIDUOS']);
});

test('FR-006 GET /api/user expone organization_primary_business_role_code=null sin tipo de negocio activo o sin organización', function (bool $withOrganization) {
    $overrides = [];

    if ($withOrganization) {
        $organization = Organization::factory()->create();
        $inactive = BusinessRole::factory()->create(['code' => 'SPEC007_INACTIVE']);
        OrganizationBusinessRole::query()->create([
            'organization_id' => $organization->id,
            'business_role_id' => $inactive->id,
            'assigned_at' => now(),
            'is_active' => false,
        ]);
        $overrides['tenant_organization_id'] = $organization->id;
    }

    createActiveUser($overrides);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_primary_business_role_code', null);
})->with([
    'organización sin rol activo' => [true],
    'usuario sin organización' => [false],
]);

// Módulos de sidebar habilitados por organización individual (2026-09-28):
// el frontend los usa para decidir qué de los 7 grupos temáticos del
// sidebar mostrarle al usuario. Ver Organization::enabledSidebarModuleCodes().
test('GET /api/user expone organization_enabled_sidebar_modules con los códigos habilitados para la organización del actor', function () {
    $organization = Organization::factory()->create();
    $sidebarModule = SidebarModule::query()->where('code', 'RESIDUOS')->firstOrFail();

    OrganizationSidebarModule::query()->create([
        'organization_id' => $organization->id,
        'sidebar_module_id' => $sidebarModule->id,
        'enabled_at' => now(),
        'is_enabled' => true,
    ]);

    createActiveUser(['tenant_organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_enabled_sidebar_modules', ['RESIDUOS']);
});

// RN-181: el email es insensible a mayúsculas en toda la capa de identidad
// (login, comandos de consola, invitaciones, gestión de usuarios) -- el
// login fallaba si el correo se escribía con distinta capitalización a como
// quedó guardado. Ver PasswordRecoveryController::findUserByEmail() para el
// patrón ya existente que este cambio generaliza.
test('RN-181: login con el email en mayúsculas distintas a como se creó el usuario también autentica (case-insensitive)', function () {
    createActiveUser(['email' => 'ana.gomez@example.com']);

    $this->postJson('/api/login', [
        'login' => 'ANA.GOMEZ@EXAMPLE.COM',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->assertOk();
});

test('web login (sin device_name) autentica por sesión', function () {
    createActiveUser();

    // EnsureFrontendRequestsAreStateful solo activa la sesión si detecta un
    // Referer/Origin que esté en SANCTUM_STATEFUL_DOMAINS (localhost:3000,
    // el puerto de Next.js).
    $this->withHeaders(['Referer' => 'http://localhost:3000'])
        ->postJson('/api/login', [
            'login' => 'ana.gomez',
            'password' => 'Passw0rd123',
        ])->assertOk();

    $this->assertAuthenticated();
});

test('login con password incorrecta incrementa failed_login_attempts y bloquea tras el umbral', function () {
    createActiveUser();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'incorrecta'])
            ->assertUnprocessable();
    }

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();
    expect($user->failed_login_attempts)->toBe(5)
        ->and($user->locked_until)->not->toBeNull();

    // Aunque la contraseña ahora sea correcta, la cuenta sigue bloqueada.
    $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'Passw0rd123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('login');
});

test('RN-033: una cuenta bloqueada NO se desbloquea sola sin importar el tiempo transcurrido', function () {
    createActiveUser();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'incorrecta'])
            ->assertUnprocessable();
    }

    // RN-033: "Los usuarios bloqueados solo podrán ser habilitados por
    // personal autorizado" -- sin mecanismo de expiración por tiempo. Se
    // viaja mucho más allá de la vieja ventana de 15 minutos para probar
    // que no existe ningún auto-desbloqueo.
    $this->travel(30)->days();

    $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'Passw0rd123'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('login');

    $this->travelBack();
});

test('RN-035: login exitoso registra un security_log LOGIN_SUCCESS', function () {
    createActiveUser();

    $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->assertOk();

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();

    $log = SecurityLog::query()->where('event_type', 'LOGIN_SUCCESS')->first();
    expect($log)->not->toBeNull()
        ->and($log->result)->toBe('SUCCESS')
        ->and($log->user_id)->toBe($user->id);
});

test('RN-035: login fallido por credenciales inválidas registra un security_log sin exponer la contraseña', function () {
    createActiveUser();

    $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'incorrecta'])
        ->assertUnprocessable();

    $log = SecurityLog::query()->where('event_type', 'LOGIN_FAILED')->first();
    expect($log)->not->toBeNull()
        ->and($log->result)->toBe('FAILURE')
        ->and($log->description)->not->toContain('incorrecta')
        ->and(json_encode($log->toArray()))->not->toContain('incorrecta');
});

test('RN-035: login con usuario inexistente registra un security_log sin user_id', function () {
    $this->postJson('/api/login', ['login' => 'no-existe', 'password' => 'lo-que-sea'])
        ->assertUnprocessable();

    $log = SecurityLog::query()->where('event_type', 'LOGIN_FAILED')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBeNull();
});

test('RN-035: login contra cuenta bloqueada registra un security_log', function () {
    createActiveUser();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'incorrecta'])
            ->assertUnprocessable();
    }

    $countBefore = SecurityLog::query()->count();

    $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'Passw0rd123'])
        ->assertUnprocessable();

    expect(SecurityLog::query()->count())->toBe($countBefore + 1);

    $log = SecurityLog::query()->latest('id')->first();
    expect($log->event_type)->toBe('LOGIN_FAILED')
        ->and($log->result)->toBe('FAILURE')
        ->and($log->description)->toContain('bloqueada');
});

test('RN-035: login contra cuenta inactiva registra un security_log', function () {
    UserStatus::query()->create(['code' => 'INACTIVE', 'name' => 'Inactivo', 'is_system' => true, 'is_active' => true]);

    createActiveUser();

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();
    $inactive = UserStatus::query()->where('code', 'INACTIVE')->firstOrFail();
    $user->forceFill(['user_status_id' => $inactive->id])->save();

    $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'Passw0rd123'])
        ->assertUnprocessable();

    $log = SecurityLog::query()->where('event_type', 'LOGIN_FAILED')->first();
    expect($log)->not->toBeNull()
        ->and($log->description)->toContain('inactiva');
});

test('RN-181: el login móvil crea el token bearer con expiración (hallazgo Alta, no queda vigente para siempre)', function () {
    createActiveUser();

    $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->assertOk();

    $token = PersonalAccessToken::query()->latest('id')->firstOrFail();

    expect($token->expires_at)->not->toBeNull()
        ->and($token->expires_at->isFuture())->toBeTrue()
        // 14 días exactos menos un margen de segundos por el tiempo real
        // que tarda en correr el request/assert. `diffInSeconds()` con
        // $absolute=true (segundo argumento) es intencional: sin él, esta
        // llamada devuelve un valor CON SIGNO (positivo o negativo según el
        // orden de los operandos), y un diff negativo grande también
        // cumpliría `toBeLessThan(5)` sin que el valor esté realmente cerca
        // de 0 -- un falso positivo detectado al corregir este hallazgo.
        ->and($token->expires_at->diffInSeconds(now()->addDays(14), true))->toBeLessThan(5);
});

test('logout revoca el token bearer usado', function () {
    createActiveUser();

    $token = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->json('token');

    expect(PersonalAccessToken::query()->count())->toBe(1);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/logout')
        ->assertOk();

    // Se verifica a nivel de BD en vez de con una segunda llamada HTTP: el
    // guard de Sanctum memoiza el usuario resuelto por request dentro del
    // mismo proceso de test, así que una getJson() posterior no siempre
    // reflejaría la revocación aunque el token ya esté borrado.
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('logout registra un security_log LOGOUT', function () {
    createActiveUser();

    $token = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->json('token');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/logout')
        ->assertOk();

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();

    $log = SecurityLog::query()->where('event_type', 'LOGOUT')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($user->id);
});

test('cambio de password rechaza reutilizar una contraseña reciente (RN-039)', function () {
    createActiveUser();

    $token = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->json('token');

    $header = ['Authorization' => "Bearer {$token}"];

    $this->withHeaders($header)->putJson('/api/password', [
        'current_password' => 'Passw0rd123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    $this->withHeaders($header)->putJson('/api/password', [
        'current_password' => 'NuevaClave123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertUnprocessable()->assertJsonValidationErrors('password');
});

test('cambio de password exitoso registra un security_log PASSWORD_CHANGED', function () {
    createActiveUser();

    $token = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->json('token');

    $this->withHeader('Authorization', "Bearer {$token}")->putJson('/api/password', [
        'current_password' => 'Passw0rd123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();

    $log = SecurityLog::query()->where('event_type', 'PASSWORD_CHANGED')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($user->id)
        ->and(json_encode($log->toArray()))->not->toContain('NuevaClave123');
});

test('cambio de password revoca los demás tokens bearer pero conserva el usado en la request actual (hallazgo Media-Alta)', function () {
    createActiveUser();

    $tokenA = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'device-a',
    ])->json('token');

    $tokenB = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'device-b',
    ])->json('token');

    expect(PersonalAccessToken::query()->count())->toBe(2);

    $this->withHeader('Authorization', "Bearer {$tokenA}")->putJson('/api/password', [
        'current_password' => 'Passw0rd123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    // El token B (otro dispositivo) queda revocado -- un token borrado de
    // `personal_access_tokens` nunca vuelve a autenticar ninguna request
    // futura (proceso/petición aparte, no comparte guard). Se verifica a
    // nivel de BD en vez de con una segunda llamada HTTP por el mismo
    // motivo documentado en "logout revoca el token bearer usado" más
    // arriba: el guard de Sanctum memoiza el usuario resuelto por request
    // dentro del mismo proceso de test, así que una getJson() posterior con
    // tokenB no reflejaría de forma confiable la revocación.
    $remaining = PersonalAccessToken::query()->get();
    expect($remaining)->toHaveCount(1)
        ->and($remaining->first()->name)->toBe('device-a');
});

test('cambio de password (web) dispara OtherDeviceLogout sobre el guard web -- revoca las demás sesiones (hallazgo Media-Alta)', function () {
    // AVISO -- por qué este test verifica el evento OtherDeviceLogout en vez
    // de simular dos sesiones (A y B) con cookies y hacer una segunda
    // llamada HTTP para comprobar que B queda rechazada: se intentó ese
    // enfoque primero y resultó estructuralmente NO confiable en Pest, por
    // una razón más profunda que el problema de memoización de guard/usuario
    // ya documentado para tokens en "logout revoca el token bearer usado".
    // `Illuminate\Session\Store::loadSession()` hace
    // `$this->attributes = array_replace($this->attributes, $this->readFromHandler())`
    // -- un MERGE, no un reemplazo -- sobre el store de sesión, que es un
    // singleton del contenedor reutilizado entre llamadas ->postJson()/
    // ->getJson() dentro del MISMO test. Eso hace que datos de sesión de una
    // llamada anterior (p. ej. el login_web_* de la sesión A) se filtren
    // hacia una request posterior aunque se le mande una cookie de sesión
    // distinta -- confirmado empíricamente: una segunda request con la
    // cookie de la sesión B, tras el cambio de password, seguía
    // autenticando como si nada hubiera pasado, y el `session_id` resuelto
    // ni siquiera coincidía con la cookie enviada. `Auth::forgetGuards()`
    // no alcanza a arreglar esto porque el problema está en el Store, no en
    // el guard.
    //
    // En cambio, `Illuminate\Auth\SessionGuard::logoutOtherDevices()`
    // dispara `Illuminate\Auth\Events\OtherDeviceLogout` de forma
    // incondicional (si hay usuario en el guard 'web') como parte de su
    // propio código -- es la única señal, sin ambigüedad de mecánica de
    // sesión de por medio, de que `revokeOtherWebSessions()` realmente llamó
    // a `Auth::guard('web')->logoutOtherDevices()` con el password correcto
    // (una llamada con password incorrecto habría lanzado antes de disparar
    // el evento).
    createActiveUser();

    Event::fake([OtherDeviceLogout::class]);

    // EnsureFrontendRequestsAreStateful solo activa la sesión con un
    // Referer/Origin dentro de SANCTUM_STATEFUL_DOMAINS (mismo patrón que el
    // test "web login (sin device_name) autentica por sesión").
    $webHeaders = ['Referer' => 'http://localhost:3000'];

    $this->withHeaders($webHeaders)->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
    ])->assertOk();

    $user = User::query()->where('username', 'ana.gomez')->firstOrFail();

    $this->withHeaders($webHeaders)->putJson('/api/password', [
        'current_password' => 'Passw0rd123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    Event::assertDispatched(
        OtherDeviceLogout::class,
        fn (OtherDeviceLogout $event): bool => $event->guard === 'web' && $event->user->is($user),
    );
});

test('cambio de password vía token bearer (móvil) NO dispara OtherDeviceLogout -- no hay sesión web que revocar', function () {
    // Complementa el test anterior: revokeOtherWebSessions() documenta que
    // es un no-op seguro para requests autenticados por token Bearer (sin
    // sesión web activa). Sin este test, ese branch tampoco tenía cobertura.
    createActiveUser();

    Event::fake([OtherDeviceLogout::class]);

    $token = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'test-device',
    ])->json('token');

    $this->withHeader('Authorization', "Bearer {$token}")->putJson('/api/password', [
        'current_password' => 'Passw0rd123',
        'password' => 'NuevaClave123',
        'password_confirmation' => 'NuevaClave123',
    ])->assertOk();

    Event::assertNotDispatched(OtherDeviceLogout::class);
});

// Hallazgo A1 (especialista-seguridad, revisión de la spec 007): la sesión
// solo lleva lo mínimo de la organización del usuario. La ficha completa
// (NIT, contactos, facturación, riesgo, contrato, observaciones) se consulta
// en su propio endpoint, con su propia autorización.
test('A1 GET /api/user lleva la organización del usuario solo con id y legal_name', function () {
    $organization = Organization::factory()->create([
        'legal_name' => 'Organización Mínima S.A.S.',
        'tax_id' => '900123456',
        'email' => 'contacto@minima.example.com',
        'phone' => '6015550000',
        'billing_email' => 'facturas@minima.example.com',
        'observations' => 'Dato interno',
    ]);

    createActiveUser(['tenant_organization_id' => $organization->id, 'organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', [
        'login' => 'ana.gomez',
        'password' => 'Passw0rd123',
        'device_name' => 'iphone-de-ana',
    ])->assertOk();

    $organizationJson = $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->json('user.organization');

    expect($organizationJson)->toBe(['id' => $organization->id, 'legal_name' => 'Organización Mínima S.A.S.']);
});

// Spec 011 (FR-016/FR-018): el asistente web calcula "hoy" con la misma zona
// que el servidor (la de la organización del tenant). `null` para el staff.
test('GET /api/user expone organization_timezone de la organización del tenant, o null para el staff', function () {
    $organization = Organization::factory()->create(['timezone' => 'America/Lima']);
    createActiveUser(['tenant_organization_id' => $organization->id]);

    $login = $this->postJson('/api/login', ['login' => 'ana.gomez', 'password' => 'Passw0rd123', 'device_name' => 'web'])->assertOk();

    $this->withHeader('Authorization', "Bearer {$login->json('token')}")
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('user.organization_timezone', 'America/Lima');

    $platform = Organization::factory()->create(['is_platform_tenant' => true, 'timezone' => 'America/Bogota']);
    $staff = User::factory()->create(['tenant_organization_id' => $platform->id]);

    $this->actingAs($staff)->getJson('/api/user')->assertOk()->assertJsonPath('user.organization_timezone', null);
});
