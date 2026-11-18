<?php

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Services\HomeSummary\HomeSummaryCard;
use App\Services\HomeSummary\HomeSummaryService;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T034, aclaraciones 19 y 21, contracts/api.md): el resumen se
// guarda 5 minutos por usuario con una clave que cambia con sus permisos,
// su organización, sus módulos y sus roles de negocio; `refresh=1` recalcula
// y reescribe (10/min por usuario); toda la API autenticada lleva un tope de
// 300/min por usuario.

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->seed(SidebarModuleSeeder::class);
    $this->gestor = CollectionRouteScenario::organization('GESTOR');
    $this->gestor->enableAllSidebarModulesByDefault();
    $this->logistics = actorWithSeededRoles(['LOGÍSTICA'], $this->gestor->id);

    HsCountingCard::$calls = 0;
    app()->instance(HomeSummaryService::class, new HomeSummaryService([new HsCountingCard]));
});

afterEach(fn () => Carbon::setTestNow());

/** Tarjeta que cuenta cuántas veces se calcula. */
class HsCountingCard extends HomeSummaryCard
{
    public static int $calls = 0;

    public function key(): string
    {
        return 'counting';
    }

    public function module(): string
    {
        return 'LOGISTICA';
    }

    public function label(): string
    {
        return 'Contadora';
    }

    public function permissions(): array
    {
        return ['transport_schedules.read'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    public function count(User $user, string $today): int
    {
        return ++self::$calls;
    }

    public function href(User $user, string $today): string
    {
        return '/admin/counting';
    }
}

function hscGet($test, User $user, string $query = '')
{
    return $test->actingAs($user)->getJson('/api/admin/home-summary'.$query);
}

test('spec 017 T034 aclaración 19: la segunda llamada sin refresh sale de la caché (no recalcula) y conserva generated_at', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $first = hscGet($this, $this->logistics)->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-11-17 10:04:00', 'America/Bogota'));
    $second = hscGet($this, $this->logistics)->assertOk();

    expect(HsCountingCard::$calls)->toBe(1)
        ->and($second->json('cards.0.count'))->toBe(1)
        ->and($second->json('generated_at'))->toBe($first->json('generated_at'))->toBe('2026-11-17T10:00:00-05:00');
});

test('spec 017 T034 aclaración 19: pasados 5 minutos se recalcula', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00:00', 'America/Bogota'));
    hscGet($this, $this->logistics)->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-11-17 10:05:01', 'America/Bogota'));
    hscGet($this, $this->logistics)->assertOk()->assertJsonPath('generated_at', '2026-11-17T10:05:01-05:00');

    expect(HsCountingCard::$calls)->toBe(2);
});

test('spec 017 T034 aclaración 19: refresh=1 recalcula y reescribe la caché', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00:00', 'America/Bogota'));
    hscGet($this, $this->logistics)->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-11-17 10:01:00', 'America/Bogota'));
    hscGet($this, $this->logistics, '?refresh=1')->assertOk()
        ->assertJsonPath('cards.0.count', 2)
        ->assertJsonPath('generated_at', '2026-11-17T10:01:00-05:00');

    // La siguiente sin refresh sirve lo recién recalculado.
    hscGet($this, $this->logistics)->assertOk()->assertJsonPath('cards.0.count', 2);
    expect(HsCountingCard::$calls)->toBe(2);
});

test('spec 017 T034 aclaración 19: cambiar los permisos del usuario cambia la clave (no sirve tarjetas viejas)', function () {
    hscGet($this, $this->logistics)->assertOk()->assertJsonPath('cards.0.key', 'counting');

    // Pierde el rol: ya no le aplica la tarjeta, aunque haya caché.
    UserRole::query()->where('user_id', $this->logistics->id)->delete();
    hscGet($this, $this->logistics->fresh())->assertOk()->assertJsonPath('cards', []);

    // Gana un permiso cualquiera: otra clave, se recalcula.
    $role = Role::factory()->create();
    foreach (['transport_schedules.read', 'branches.read'] as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }
    UserRole::query()->create(['user_id' => $this->logistics->id, 'role_id' => $role->id, 'is_active' => true]);
    hscGet($this, $this->logistics->fresh())->assertOk()->assertJsonPath('cards.0.count', 2);
});

test('spec 017 T034 aclaración 19: deshabilitar un módulo o cambiar los roles de negocio cambia la clave; cada usuario tiene la suya', function () {
    hscGet($this, $this->logistics)->assertOk();
    $otherUser = actorWithSeededRoles(['LOGÍSTICA'], $this->gestor->id);
    hscGet($this, $otherUser)->assertOk()->assertJsonPath('cards.0.count', 2);

    $this->gestor->sidebarModules()->updateExistingPivot(\App\Models\SidebarModule::query()->where('code', 'LOGISTICA')->value('id'), ['is_enabled' => false]);
    hscGet($this, $this->logistics)->assertOk()->assertJsonPath('cards', []);

    $this->gestor->sidebarModules()->updateExistingPivot(\App\Models\SidebarModule::query()->where('code', 'LOGISTICA')->value('id'), ['is_enabled' => true]);
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $this->gestor->id,
        'business_role_id' => \App\Models\BusinessRole::query()->where('code', 'GENERATOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true,
    ]);
    hscGet($this, $this->logistics)->assertOk()->assertJsonPath('cards.0.count', 3);
});

test('spec 017 T034 aclaración 21: refresh=1 admite 10 por minuto por usuario; la 11 da 429 con Retry-After, sin afectar las llamadas sin refresh ni a otro usuario', function () {
    foreach (range(1, 10) as $ignored) {
        hscGet($this, $this->logistics, '?refresh=1')->assertOk();
    }

    hscGet($this, $this->logistics, '?refresh=1')->assertStatus(429)->assertHeader('Retry-After');
    hscGet($this, $this->logistics)->assertOk();
    hscGet($this, actorWithSeededRoles(['LOGÍSTICA'], $this->gestor->id), '?refresh=1')->assertOk();
});

test('spec 017 T034 aclaración 21: refresh solo acepta un booleano', function () {
    hscGet($this, $this->logistics, '?refresh=talvez')->assertUnprocessable()->assertJsonValidationErrors('refresh');
});

test('spec 017 T034 aclaración 21: tope general de 300 peticiones por minuto por usuario en la API autenticada', function () {
    foreach (range(1, 300) as $ignored) {
        $this->actingAs($this->logistics)->getJson('/api/user')->assertOk();
    }

    $this->actingAs($this->logistics)->getJson('/api/user')->assertStatus(429)->assertHeader('Retry-After');
    // Otro usuario tiene su propio balde.
    $this->actingAs(actorWithSeededRoles(['LOGÍSTICA'], $this->gestor->id))->getJson('/api/user')->assertOk();
});

test('spec 017 T034 aclaración 21: el staff también usa la caché (clave propia, sin organización cliente)', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));

    hscGet($this, $staff)->assertOk()->assertJsonPath('cards', []);
    hscGet($this, $staff)->assertOk();
    expect(HsCountingCard::$calls)->toBe(0);
});

/** @return list<string> */
function hscQueries(callable $callback): array
{
    \Illuminate\Support\Facades\DB::flushQueryLog();
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $callback();
    $queries = array_column(\Illuminate\Support\Facades\DB::getQueryLog(), 'query');
    \Illuminate\Support\Facades\DB::disableQueryLog();

    return $queries;
}

function hscCount(array $queries, string $needle): int
{
    return count(array_filter($queries, fn (string $query) => str_contains($query, $needle)));
}

test('spec 017 T036a: el contexto (organización, permisos, módulos, roles de negocio) se resuelve una sola vez por petición, en el hit y en el miss', function () {
    $user = $this->logistics->fresh();

    $miss = hscQueries(fn () => hscGet($this, $user, '?refresh=1')->assertOk()->assertJsonPath('cards.0.key', 'counting'));
    $hit = hscQueries(fn () => hscGet($this, $user)->assertOk());

    foreach ([$miss, $hit] as $queries) {
        expect(hscCount($queries, 'organization_sidebar_modules'))->toBe(1)
            ->and(hscCount($queries, 'organization_business_roles'))->toBe(1)
            // Permisos efectivos en una sola consulta; ninguna por permiso (`hasPermission`).
            ->and(hscCount($queries, 'role_permissions'))->toBe(1)
            ->and(hscCount($queries, 'from "organizations" where "organizations"."id" = ?'))->toBeLessThanOrEqual(1);
    }
});
