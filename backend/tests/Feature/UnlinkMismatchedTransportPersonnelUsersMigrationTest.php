<?php

use App\Models\Person;
use App\Models\TransportPersonnel;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US6, revisión de seguridad US6 M1, aclaración 29): la migración
// de datos desliga las cuentas heredadas cuya persona no es la de la ficha
// (o que no tienen persona). Las de la misma persona quedan intactas.

function runUnlinkMismatchedMigration(): void
{
    $migration = include database_path('migrations/2026_11_13_000006_unlink_mismatched_transport_personnel_users.php');
    $migration->up();
}

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

test('M1: desliga la ficha cuya cuenta es de otra persona o no tiene persona; deja la de la misma persona', function () {
    $this->s->driverUser->forceFill(['person_id' => Person::factory()->create()->id])->save();
    $this->s->assistantUser->forceFill(['person_id' => null])->save();

    runUnlinkMismatchedMigration();

    expect($this->s->driver->fresh()->user_id)->toBeNull()
        ->and($this->s->assistant->fresh()->user_id)->toBeNull()
        ->and($this->s->otherDriver->fresh()->user_id)->toBe($this->s->otherDriverUser->id)
        ->and($this->s->subgestorDriver->fresh()->user_id)->toBe($this->s->subgestorDriverUser->id);
});

test('M1: también desliga fichas borradas (soft delete) con vínculo de otra persona', function () {
    $this->s->otherDriverUser->forceFill(['person_id' => Person::factory()->create()->id])->save();
    $this->s->otherDriver->delete();

    runUnlinkMismatchedMigration();

    expect(TransportPersonnel::withTrashed()->find($this->s->otherDriver->id)->user_id)->toBeNull();
});

test('M1: es idempotente -- correrla dos veces no cambia nada más', function () {
    $this->s->driverUser->forceFill(['person_id' => Person::factory()->create()->id])->save();

    runUnlinkMismatchedMigration();
    runUnlinkMismatchedMigration();

    expect($this->s->driver->fresh()->user_id)->toBeNull()
        ->and($this->s->assistant->fresh()->user_id)->toBe($this->s->assistantUser->id);
});
