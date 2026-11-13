<?php

use App\Models\Role;
use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\UserStatus;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US6, T066, aclaración 30): no se puede confirmar ni poner en ruta
// un recorrido cuyo conductor o auxiliar (si tiene) no tenga una cuenta
// activa ligada a su ficha, con el rol Conductor/Auxiliar.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
});

function crewConfirm($test, TransportRoute $route)
{
    return $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version]);
}

test('T066: el escenario liga a cada ficha una cuenta activa de la misma persona', function () {
    foreach (['driver' => 'driverUser', 'assistant' => 'assistantUser', 'otherDriver' => 'otherDriverUser', 'subgestorDriver' => 'subgestorDriverUser'] as $personnel => $user) {
        expect($this->s->{$personnel}->fresh()->user_id)->toBe($this->s->{$user}->id)
            ->and($this->s->{$user}->person_id)->toBe($this->s->{$personnel}->person_id)
            ->and($this->s->{$user}->hasRole('CONDUCTOR_AUXILIAR'))->toBeTrue();
    }

    crewConfirm($this, $this->route)->assertOk();
});

test('T066: conductor sin cuenta ligada -> 422 CREW_ACCOUNT_REQUIRED con quién falta; el recorrido sigue en Borrador', function () {
    $this->s->driver->forceFill(['user_id' => null])->save();

    $response = crewConfirm($this, $this->route)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
        ->assertJsonValidationErrors('crew');

    expect($response->json('missing_crew'))->toBe([[
        'role' => 'CONDUCTOR',
        'transport_personnel_id' => $this->s->driver->id,
        'name' => $this->s->driver->person->full_name,
    ]])
        ->and($response->json('errors.crew.0'))->toContain('conductor')
        ->and($this->route->fresh()->statusCode())->toBe('BOR');
});

test('T066: auxiliar sin cuenta -> 422 con AUXILIAR; los dos sin cuenta -> los dos', function () {
    $this->s->assistant->forceFill(['user_id' => null])->save();

    crewConfirm($this, $this->route)->assertUnprocessable()
        ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
        ->assertJsonPath('missing_crew.0.role', 'AUXILIAR')
        ->assertJsonCount(1, 'missing_crew');

    $this->s->driver->forceFill(['user_id' => null])->save();

    crewConfirm($this, $this->route)->assertUnprocessable()
        ->assertJsonPath('missing_crew.0.role', 'CONDUCTOR')
        ->assertJsonPath('missing_crew.1.role', 'AUXILIAR');
});

test('T066: sin auxiliar asignado solo se exige la cuenta del conductor', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ], ['transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null, 'departure_at' => now()->addDays(2)->setTime(12, 0)->toIso8601ZuluString()]));
    $this->s->assistant->forceFill(['user_id' => null])->save();

    crewConfirm($this, $route)->assertOk();
});

test('T066: la cuenta debe estar activa (no pendiente de activar, suspendida ni inactiva)', function (string $case) {
    $user = $this->s->driverUser;

    match ($case) {
        'pending' => $user->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación'])->id])->save(),
        'suspended' => $user->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'SUSPENDED'], ['name' => 'Suspendido'])->id])->save(),
        'inactive' => $user->forceFill(['is_active' => false])->save(),
        'deleted' => $user->delete(),
    };

    crewConfirm($this, $this->route)->assertUnprocessable()->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED');
})->with(['pending', 'suspended', 'inactive', 'deleted']);

test('T066: la cuenta debe tener el rol Conductor/Auxiliar vigente, ser de la organización y de la misma persona', function (string $case) {
    $user = $this->s->driverUser;

    match ($case) {
        'role_revoked' => $user->roles()->updateExistingPivot(Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->value('id'), ['is_active' => false]),
        'other_org' => $user->forceFill(['tenant_organization_id' => $this->s->subgestor->id])->save(),
        'other_person' => $user->forceFill(['person_id' => null])->save(),
    };

    crewConfirm($this, $this->route)->assertUnprocessable()->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED');
})->with(['role_revoked', 'other_org', 'other_person']);

test('T066: poner en ruta (salida del inicio) también exige las cuentas', function () {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $this->s->assistant->forceFill(['user_id' => null])->save();

    $this->s->depart($this, $this->s->gestorUser, $route)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
        ->assertJsonPath('missing_crew.0.role', 'AUXILIAR');

    expect($route->fresh()->statusCode())->toBe('CONF');

    $this->s->assistant->forceFill(['user_id' => $this->s->assistantUser->id])->save();
    $this->s->depart($this, $this->s->gestorUser, $route)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
});

// ---- Spec 014 (US6, T071): `missing_crew` en el detalle del recorrido ----

test('T071: el detalle del recorrido trae missing_crew (misma forma que el 422) para avisar antes de confirmar', function () {
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
        ->assertOk()->assertJsonPath('collection_route.missing_crew', []);

    $this->s->driver->forceFill(['user_id' => null])->save();

    $response = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk();

    expect($response->json('collection_route.missing_crew'))->toBe([[
        'role' => 'CONDUCTOR',
        'transport_personnel_id' => $this->s->driver->id,
        'name' => $this->s->driver->person->full_name,
    ]]);
});

test('T071: missing_crew solo para quien gestiona el recorrido; al Conductor/Auxiliar le llega null', function () {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);

    $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$route->id}")
        ->assertOk()->assertJsonPath('collection_route.missing_crew', null);
});

test('hallazgo 7: missing_crew solo se calcula en Borrador y Confirmado; en ruta, finalizado o cancelado llega []', function (string $code) {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $this->s->driver->forceFill(['user_id' => null])->save();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")
        ->assertOk()->assertJsonPath('collection_route.missing_crew.0.role', 'CONDUCTOR');

    $route->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', $code)->value('id'),
        ...($code === 'FIN' ? ['finished_at' => now()] : []),
    ])->save();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")
        ->assertOk()->assertJsonPath('collection_route.missing_crew', []);
})->with(['EJEC', 'FIN', 'CANC']);
