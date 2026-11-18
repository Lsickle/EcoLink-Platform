<?php

use App\Models\Organization;
use App\Models\OrganizationSidebarModule;
use App\Models\SidebarModule;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;
use App\Services\HomeSummary\HomeSummaryService;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T002, contracts/api.md, research R1/R3, data-model "Catálogo" y
// "Orden"): GET /api/admin/home-summary. Visibilidad por permiso + módulo
// habilitado + audiencia + perspectiva de negocio (nunca por nombre de rol),
// fallo aislado por tarjeta (FR-009) y orden por módulo del menú (FR-005).

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->seed(SidebarModuleSeeder::class);

    $this->gestor = CollectionRouteScenario::organization('GESTOR');
    $this->gestor->enableAllSidebarModulesByDefault();
    $this->generator = CollectionRouteScenario::organization('GENERATOR');
    $this->generator->enableAllSidebarModulesByDefault();

    // LOGÍSTICA tiene `transport_schedules.read` (sembrado).
    $this->logistics = actorWithSeededRoles(['LOGÍSTICA'], $this->gestor->id);
    $this->staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
});

/**
 * Tarjeta de prueba: no toca la base, cuenta lo que se le diga.
 *
 * @param  list<string>  $permissions
 * @param  list<string>|null  $businessRoles
 * @param  list<array{key: string, label: string, count: int}>  $breakdown
 */
function hsFakeCard(string $key, string $module, array $permissions, string $audience = HomeSummaryCard::AUDIENCE_TENANT, ?array $businessRoles = null, int $count = 1, array $breakdown = [], bool $throws = false): HomeSummaryCard
{
    return new class($key, $module, $permissions, $audience, $businessRoles, $count, $breakdown, $throws) extends HomeSummaryCard
    {
        public function __construct(
            private string $cardKey,
            private string $cardModule,
            private array $cardPermissions,
            private string $cardAudience,
            private ?array $cardBusinessRoles,
            private int $cardCount,
            private array $cardBreakdown,
            private bool $throws,
        ) {}

        public function key(): string
        {
            return $this->cardKey;
        }

        public function module(): string
        {
            return $this->cardModule;
        }

        public function label(): string
        {
            return 'Tarjeta '.$this->cardKey;
        }

        public function permissions(): array
        {
            return $this->cardPermissions;
        }

        public function audience(): string
        {
            return $this->cardAudience;
        }

        public function businessRoles(): ?array
        {
            return $this->cardBusinessRoles;
        }

        public function count(User $user, string $today): int
        {
            if ($this->throws) {
                throw new RuntimeException('fallo de prueba con dato sensible');
            }

            if ($this->cardKey === 'bad_sql') {
                \Illuminate\Support\Facades\DB::select('select * from tabla_que_no_existe');
            }

            if ($this->cardKey === 'db_ok') {
                return \App\Models\Organization::query()->whereKey($user->tenant_organization_id)->count();
            }

            return $this->cardCount;
        }

        public function breakdown(User $user, string $today): array
        {
            return $this->cardBreakdown;
        }

        public function href(User $user, string $today): string
        {
            if ($this->cardKey === 'bad_href_sql') {
                \Illuminate\Support\Facades\DB::select('select * from otra_tabla_que_no_existe');
            }

            return '/admin/'.$this->cardKey.'?date='.$today;
        }
    };
}

/** @param  list<HomeSummaryCard>  $cards */
function hsWithCards($test, array $cards): void
{
    app()->instance(HomeSummaryService::class, new HomeSummaryService($cards));
}

function hsSummary($test, User $user)
{
    return $test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk();
}

test('spec 017 contracts: 401 sin sesión', function () {
    $this->getJson('/api/admin/home-summary?refresh=1')->assertUnauthorized();
});

test('spec 017 contracts: 200 con generated_at, today y timezone de la organización del usuario', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-18 03:30:00', 'UTC')); // 22:30 del 17 en Bogotá
    hsWithCards($this, []);

    hsSummary($this, $this->logistics)
        ->assertJsonPath('today', '2026-11-17')
        ->assertJsonPath('timezone', 'America/Bogota')
        ->assertJsonPath('generated_at', '2026-11-17T22:30:00-05:00')
        ->assertJsonPath('cards', []);

    $this->gestor->forceFill(['timezone' => 'America/Lima'])->save();
    hsSummary($this, $this->logistics)->assertJsonPath('timezone', 'America/Lima');

    // El personal de EcoLink usa Bogotá aunque su organización tenga otra zona.
    Organization::query()->where('is_platform_tenant', true)->update(['timezone' => 'Europe/Madrid']);
    hsSummary($this, $this->staff->fresh())
        ->assertJsonPath('timezone', 'America/Bogota')
        ->assertJsonPath('today', '2026-11-17');

    Carbon::setTestNow();
});

test('spec 017 FR-010: un usuario sin tarjetas aplicables recibe cards vacío', function () {
    hsWithCards($this, [hsFakeCard('routes', 'LOGISTICA', ['transport_schedules.read'])]);
    $noPermissions = User::factory()->create(['tenant_organization_id' => $this->gestor->id]);

    hsSummary($this, $noPermissions)->assertJsonPath('cards', []);
});

test('spec 017 FR-003 / R3: sin el permiso de la vista destino la tarjeta no aparece', function () {
    hsWithCards($this, [
        hsFakeCard('visible', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('hidden', 'LOGISTICA', ['permiso.que.nadie.tiene']),
        // Permisos en OR (como el menú): basta uno.
        hsFakeCard('any_of', 'ORGANIZACION', ['permiso.que.nadie.tiene', 'transport_schedules.read']),
    ]);

    expect(collect(hsSummary($this, $this->logistics)->json('cards'))->pluck('key')->sort()->values()->all())
        ->toBe(['any_of', 'visible']);
});

test('spec 017 FR-003 / R3: con el módulo deshabilitado para la organización la tarjeta no aparece aunque tenga el permiso', function () {
    hsWithCards($this, [hsFakeCard('routes', 'LOGISTICA', ['transport_schedules.read'])]);

    OrganizationSidebarModule::query()
        ->where('organization_id', $this->gestor->id)
        ->where('sidebar_module_id', SidebarModule::query()->where('code', 'LOGISTICA')->value('id'))
        ->update(['is_enabled' => false]);

    hsSummary($this, $this->logistics)->assertJsonPath('cards', []);
});

test('spec 017 aclaración 1 / FR-015: una tarjeta tenant no aparece al staff y una staff no aparece al tenant', function () {
    hsWithCards($this, [
        hsFakeCard('tenant_card', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('staff_card', 'PLATAFORMA', ['users.create'], HomeSummaryCard::AUDIENCE_STAFF),
    ]);
    $tenantAdmin = actorWithSeededRoles(['ADMINISTRADOR', 'LOGÍSTICA'], $this->gestor->id);

    expect(collect(hsSummary($this, $this->staff)->json('cards'))->pluck('key')->all())->toBe(['staff_card'])
        ->and(collect(hsSummary($this, $tenantAdmin)->json('cards'))->pluck('key')->all())->toBe(['tenant_card']);
});

test('spec 017 R3: una tarjeta con perspectiva GENERATOR no aparece a un Gestor puro', function () {
    hsWithCards($this, [
        hsFakeCard('generator_card', 'SERVICIOS', ['transport_schedules.read'], businessRoles: ['GENERATOR']),
        hsFakeCard('approver_card', 'SERVICIOS', ['transport_schedules.read'], businessRoles: ['GESTOR', 'SUBGESTOR']),
    ]);
    $generatorLogistics = actorWithSeededRoles(['LOGÍSTICA'], $this->generator->id);

    expect(collect(hsSummary($this, $this->logistics)->json('cards'))->pluck('key')->all())->toBe(['approver_card'])
        ->and(collect(hsSummary($this, $generatorLogistics)->json('cards'))->pluck('key')->all())->toBe(['generator_card']);
});

test('spec 017 FR-009: una tarjeta que lanza excepción queda unavailable con count null y las demás siguen ok; se registra con su key y sin datos del usuario', function () {
    Log::spy();
    hsWithCards($this, [
        hsFakeCard('boom', 'LOGISTICA', ['transport_schedules.read'], throws: true),
        hsFakeCard('fine', 'LOGISTICA', ['transport_schedules.read'], count: 4),
    ]);

    $cards = collect(hsSummary($this, $this->logistics)->json('cards'))->keyBy('key');

    expect($cards['boom'])->toMatchArray(['status' => 'unavailable', 'count' => null, 'breakdown' => []])
        ->and($cards['boom']['href'])->toStartWith('/admin/boom')
        ->and($cards['fine'])->toMatchArray(['status' => 'ok', 'count' => 4]);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
        $flat = json_encode($context);

        return ($context['key'] ?? null) === 'boom'
            && ! str_contains($flat, 'dato sensible')
            && ! str_contains($flat, (string) $this->logistics->email);
    })->once();
});

test('spec 017 FR-007 / contracts: desglose sin estados en cero, forma de cada tarjeta', function () {
    hsWithCards($this, [hsFakeCard('routes', 'LOGISTICA', ['transport_schedules.read'], count: 3, breakdown: [
        ['key' => 'BOR', 'label' => 'Borradores', 'count' => 0],
        ['key' => 'CONF', 'label' => 'Confirmados', 'count' => 2],
        ['key' => 'EJEC', 'label' => 'En ruta', 'count' => 1],
    ])]);

    hsSummary($this, $this->logistics)->assertJsonPath('cards.0', [
        'key' => 'routes',
        'module' => 'LOGISTICA',
        'label' => 'Tarjeta routes',
        'status' => 'ok',
        'count' => 3,
        'breakdown' => [
            ['key' => 'CONF', 'label' => 'Confirmados', 'count' => 2],
            ['key' => 'EJEC', 'label' => 'En ruta', 'count' => 1],
        ],
        'href' => '/admin/routes?date='.now('America/Bogota')->toDateString(),
    ]);
});

test('spec 017 FR-005 / data-model Orden: por módulo en el orden del menú y, dentro del módulo, en el orden del catálogo', function () {
    hsWithCards($this, [
        hsFakeCard('ops', 'OPERACIONES', ['transport_schedules.read']),
        hsFakeCard('log_b', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('serv', 'SERVICIOS', ['transport_schedules.read']),
        hsFakeCard('log_a', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('org', 'ORGANIZACION', ['transport_schedules.read']),
        hsFakeCard('res', 'RESIDUOS', ['transport_schedules.read']),
    ]);

    expect(collect(hsSummary($this, $this->logistics)->json('cards'))->pluck('key')->all())
        ->toBe(['org', 'res', 'serv', 'log_b', 'log_a', 'ops']);
});

test('spec 017 FR-009: un error de base de datos en una tarjeta no tumba las consultas de las demás (también dentro de una transacción)', function () {
    hsWithCards($this, [
        hsFakeCard('bad_sql', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('db_ok', 'LOGISTICA', ['transport_schedules.read']),
    ]);

    $cards = collect(hsSummary($this, $this->logistics)->json('cards'))->keyBy('key');

    expect($cards['bad_sql']['status'])->toBe('unavailable')
        ->and($cards['db_ok'])->toMatchArray(['status' => 'ok', 'count' => 1]);
});

test('spec 017 T034 hallazgo #3: el href se calcula en el mismo savepoint que el número; si su consulta falla, la tarjeta queda unavailable y las demás siguen', function () {
    hsWithCards($this, [
        hsFakeCard('bad_href_sql', 'LOGISTICA', ['transport_schedules.read']),
        hsFakeCard('db_ok', 'LOGISTICA', ['transport_schedules.read']),
    ]);

    $cards = collect(hsSummary($this, $this->logistics)->json('cards'))->keyBy('key');

    expect($cards['bad_href_sql'])->toMatchArray(['status' => 'unavailable', 'count' => null])
        ->and($cards['db_ok'])->toMatchArray(['status' => 'ok', 'count' => 1]);
});
