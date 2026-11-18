<?php

use App\Models\User;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T011, US1 escenario 2, FR-006, SC-002, SC-003): tarjeta "Por
// programar" = `pending_count` del tablero (solicitudes APROBADAS con residuos
// aceptados sin programar que le toca programar a la organización); enlaza al
// Planificador con el panel de pendientes.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00', 'America/Bogota'));
    $this->s = CollectionRouteScenario::make($this);
    $this->seed(SidebarModuleSeeder::class);
    $this->s->gestor->enableAllSidebarModulesByDefault();
    $this->s->subgestor->enableAllSidebarModulesByDefault();
});

afterEach(fn () => Carbon::setTestNow());

/** @return array<string, mixed>|null */
function tscCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'to_schedule');
}

function tscBoardPending($test, User $user): int
{
    return $test->actingAs($user)->getJson('/api/admin/collection-routes/board?date=2026-11-17')->assertOk()->json('pending_count');
}

test('spec 017 T011 US1-2 / SC-002: cuenta las solicitudes aprobadas sin programar, igual que pending_count del tablero; una ya en un recorrido deja de contar', function () {
    expect(tscCard($this, $this->s->gestorUser))->toBe([
        'key' => 'to_schedule',
        'module' => 'LOGISTICA',
        'label' => 'Por programar',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/collection-routes?date=2026-11-17&panel=pending',
    ])->and(tscBoardPending($this, $this->s->gestorUser))->toBe(2);

    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]));

    expect(tscCard($this, $this->s->gestorUser)['count'])->toBe(1)
        ->and(tscBoardPending($this, $this->s->gestorUser))->toBe(1);
});

test('spec 017 T011 SC-003: lo que le toca programar a otra organización no cuenta', function () {
    // Cadena y delegada (requestC, requestCDelegated) las programa el Subgestor (spec 012 FR-014).
    expect(tscCard($this, $this->s->subgestorUser)['count'])->toBe(2)
        ->and(tscBoardPending($this, $this->s->subgestorUser))->toBe(2)
        ->and(tscCard($this, $this->s->gestorUser)['count'])->toBe(2);
});

test('spec 017 T011 aclaración 1: el personal de EcoLink no recibe la tarjeta', function () {
    expect(tscCard($this, $this->s->staffUser()))->toBeNull();
});
