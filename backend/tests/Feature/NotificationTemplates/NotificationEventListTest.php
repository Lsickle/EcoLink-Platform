<?php

use App\Models\NotificationEvent;
use App\Models\Role;

// Spec 023 (T019; contracts §1; FR-001, FR-016, FR-017): lista de los 36
// avisos agrupables por módulo, con filtros, solo para el staff ADMINISTRADOR.

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
});

const NT23_LIST = '/api/admin/notification-events';

test('spec 023 FR-001: lista los 37 avisos (36 + el de ocupación de la spec 027) ordenados por módulo con estado, criticidad, destinatarios y último cambio', function () {
    $logistics = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $this->actingAs($this->staff)->putJson(NT23_LIST.'/weight_distribution.pending', ['expected_version' => 1, 'role_ids' => [$logistics->id]])->assertOk();

    $response = $this->actingAs($this->staff)->getJson(NT23_LIST)->assertOk();
    $data = collect($response->json('data'));

    expect($data)->toHaveCount(37)
        ->and($data->pluck('category')->all())->toBe($data->pluck('category')->sort()->values()->all())
        ->and(array_keys($data->first()))->toBe(['code', 'name', 'category', 'is_active', 'criticality', 'recipient_mode', 'permission_code', 'role_count', 'roles', 'updated_at', 'updated_by'])
        ->and($response->json('meta.categories'))->toBe(NotificationEvent::query()->distinct()->orderBy('category')->pluck('category')->all());

    $edited = $data->firstWhere('code', 'weight_distribution.pending');
    expect($edited['role_count'])->toBe(1)
        ->and($edited['roles'])->toBe([['id' => $logistics->id, 'name' => $logistics->name]])
        ->and($edited['updated_by']['name'])->not->toBeEmpty()
        ->and($edited['updated_at'])->not->toBeNull()
        ->and($edited['criticality'])->toBe('CRITICAL')
        ->and($data->firstWhere('code', 'crew.assigned')['updated_by'])->toBeNull()
        ->and($data->firstWhere('code', 'crew.assigned')['recipient_mode'])->toBe('FIXED');
});

test('spec 023 FR-001: filtra por módulo, estado y criticidad', function () {
    $this->actingAs($this->staff)->putJson(NT23_LIST.'/service_request.submitted', ['expected_version' => 1, 'is_active' => false])->assertOk();

    expect(collect($this->actingAs($this->staff)->getJson(NT23_LIST.'?category=certificates')->assertOk()->json('data'))->pluck('category')->unique()->all())->toBe(['certificates'])
        ->and($this->actingAs($this->staff)->getJson(NT23_LIST.'?category=certificates')->json('data'))->toHaveCount(4)
        ->and(collect($this->actingAs($this->staff)->getJson(NT23_LIST.'?active=0')->assertOk()->json('data'))->pluck('code')->all())->toBe(['service_request.submitted'])
        ->and(collect($this->actingAs($this->staff)->getJson(NT23_LIST.'?active=false')->assertOk()->json('data'))->pluck('code')->all())->toBe(['service_request.submitted'])
        ->and($this->actingAs($this->staff)->getJson(NT23_LIST.'?active=1')->json('data'))->toHaveCount(36)
        ->and($this->actingAs($this->staff)->getJson(NT23_LIST.'?active=true')->json('data'))->toHaveCount(36)
        ->and($this->actingAs($this->staff)->getJson(NT23_LIST.'?criticality=CRITICAL')->json('data'))->toHaveCount(7)
        ->and($this->actingAs($this->staff)->getJson(NT23_LIST.'?criticality=CRITICAL&category=reception')->json('data'))->toHaveCount(1);

    $this->actingAs($this->staff)->getJson(NT23_LIST.'?category=otra')->assertUnprocessable()->assertJsonValidationErrors(['category']);
    $this->actingAs($this->staff)->getJson(NT23_LIST.'?criticality=URGENTE')->assertUnprocessable()->assertJsonValidationErrors(['criticality']);
    $this->actingAs($this->staff)->getJson(NT23_LIST.'?active=quizas')->assertUnprocessable()->assertJsonValidationErrors(['active']);
});

test('spec 023 FR-016: cualquier otro actor recibe 404, aun con filtros inválidos', function () {
    foreach ([nt23ClientAdmin(), nt23Staff(['LOGÍSTICA'])] as $actor) {
        $this->actingAs($actor)->getJson(NT23_LIST)->assertNotFound();
        $this->actingAs($actor)->getJson(NT23_LIST.'?category=otra')->assertNotFound();
    }
});

test('spec 023 FR-016: sin sesión, 401', function () {
    $this->getJson(NT23_LIST)->assertUnauthorized();
});
