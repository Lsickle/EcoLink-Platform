<?php

use App\Models\BusinessRole;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\OrganizationBusinessRole;
use App\Models\Person;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Services\CollectionRouteEditor;
use App\Services\UnloadReceptionService;
use App\Services\UnloadTolerance;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (T029): cierre de los hallazgos técnicos de la revisión de
// seguridad (research "Revisión de seguridad (T028…)", T1–T9 y N3) y de la
// aclaración 13 (receptora = transportador, firmantes distintos).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function ursfDeclared($test, float $kg = 100): UnloadReception
{
    $test->r->loadOnlyA($kg);
    $test->r->declare($test->m->unload)->assertOk();

    return $test->r->receptionFor($test->m->unload);
}

/** El trigger de T3 rechaza la escritura (en un savepoint, para seguir usando la conexión). */
function ursfTriggerRejects(Closure $write): void
{
    try {
        DB::transaction($write);
    } catch (QueryException $exception) {
        expect($exception->getMessage())->toContain('spec 015, T029');

        return;
    }

    throw new RuntimeException('El trigger no rechazó la escritura.');
}

function ursfWeighed($test): UnloadReception
{
    $reception = ursfDeclared($test);
    $test->r->weigh($reception)->assertOk();

    return $reception->fresh();
}

test('T1: cancel, complete, inspect-items y generate de la Fase 5 no aplican a un MDE de recorrido (403)', function () {
    $reception = ursfWeighed($this);
    $manifest = $reception->manifestUnload()->firstOrFail();
    $plant = $this->r->plantUser();

    $this->actingAs($plant)->postJson("/api/admin/manifest-unloads/{$manifest->id}/cancel")->assertForbidden();
    $this->actingAs($plant)->postJson("/api/admin/manifest-unloads/{$manifest->id}/complete")->assertForbidden();
    $this->actingAs($plant)->postJson("/api/admin/manifest-unloads/{$manifest->id}/generate")->assertForbidden();
    $this->actingAs($plant)->postJson("/api/admin/manifest-unloads/{$manifest->id}/inspect-items", [
        'received_total_weight_kg' => 1, 'items' => [['id' => 1, 'received_quantity' => 1]],
    ])->assertForbidden();
    $this->actingAs($this->s->staffUser())->postJson("/api/admin/manifest-unloads/{$manifest->id}/cancel")->assertForbidden();

    expect($manifest->fresh()->manifestStatus->code)->toBe('GENERATED')
        ->and($manifest->fresh()->is_active)->toBeTrue()
        ->and($reception->fresh()->status)->toBe(UnloadReception::STATUS_WEIGHED);
});

test('T1: el flujo viejo de la Fase 5 se sigue cancelando', function () {
    $old = ManifestUnload::factory()->create();
    $old->forceFill(['manifest_status_id' => \App\Models\ManifestStatus::query()->where('code', 'GENERATED')->value('id')])->save();

    $this->actingAs($this->s->staffUser())->postJson("/api/admin/manifest-unloads/{$old->id}/cancel")->assertOk();
});

test('T2, aclaración 13: quien firma como transportador no puede ser la misma persona que firmó como receptor (422)', function () {
    $reception = ursfWeighed($this);
    // El conductor también es OPERACIONES de la receptora (misma organización que transporta).
    \App\Models\UserRole::query()->create([
        'user_id' => $this->s->driverUser->id, 'role_id' => \App\Models\Role::query()->where('code', 'OPERACIONES')->value('id'), 'is_active' => true,
    ]);
    $driver = $this->s->driverUser->fresh();

    $this->r->signAsReceiver($reception, $driver)->assertOk();
    $this->r->signAsCarrier($reception, $driver)->assertUnprocessable()
        ->assertJsonPath('code', 'SAME_SIGNER')
        ->assertJsonValidationErrors('role');

    expect(ManifestUnloadSignature::query()->count())->toBe(1);

    // El auxiliar, otra persona, sí firma.
    $this->r->signAsCarrier($reception, $this->s->assistantUser)->assertOk();
});

test('aclaración 13: el MDE indica "Receptora = transportador" cuando la receptora es la organización del recorrido', function () {
    $reception = ursfWeighed($this);
    $manifest = $reception->manifestUnload()->firstOrFail();

    expect($manifest->content_snapshot['receiver_is_carrier'])->toBeTrue();

    $html = \App\Services\ManifestUnloadPdfRenderer::renderHtml($manifest->content_snapshot, [], str_repeat('ab', 32));
    expect($html)->toContain('Receptora = transportador');
});

test('aclaración 13: en la cadena (transportador Subgestor, planta del Gestor) no se marca', function () {
    $this->m->withChainFlow();
    $this->m->signBoth($this->m->collect($this->m->pickupC));
    ManifestLoadScenario::departAll($this, $this->s->subgestorUser, $this->m->pickupC);
    $this->r->declare($this->m->chainUnload, [], $this->s->subgestorDriverUser)->assertOk();
    $reception = $this->r->receptionFor($this->m->chainUnload);
    $this->r->weigh($reception)->assertOk();

    $snapshot = $reception->fresh()->manifestUnload()->firstOrFail()->content_snapshot;
    expect($snapshot['receiver_is_carrier'])->toBeFalse()
        ->and(\App\Services\ManifestUnloadPdfRenderer::renderHtml($snapshot, [], str_repeat('ab', 32)))->not->toContain('Receptora = transportador');
});

test('T3: con la recepción CLOSED, los pesos, diferencias, tolerancia y conciliación quedan congelados; pending_unload sí cambia', function () {
    $reception = $this->r->unloadStop($this->r->loadOnlyA(100)->m->unload);
    $group = $reception->groups()->sole();

    foreach (['received_weight_kg' => 1, 'declared_unload_kg' => 1, 'discrepancy_kg' => 1, 'discrepancy_percentage' => 1, 'tolerance_percent' => 1, 'requires_conciliation' => true] as $column => $value) {
        ursfTriggerRejects(fn () => DB::table('unload_reception_groups')->where('id', $group->id)->update([$column => $value]));
    }

    ursfTriggerRejects(fn () => DB::table('unload_receptions')->where('id', $reception->id)->update(['requires_conciliation' => true]));
    ursfTriggerRejects(fn () => DB::table('unload_receptions')->where('id', $reception->id)->update(['status' => 'OPEN']));

    DB::table('unload_reception_groups')->where('id', $group->id)->update(['pending_unload' => true]);
    expect($group->fresh()->pending_unload)->toBeTrue();
});

test('T3: fuera de OPEN no se borran recepciones, grupos ni su trazabilidad', function () {
    $reception = ursfDeclared($this);
    $group = $reception->groups()->sole();

    ursfTriggerRejects(fn () => DB::table('unload_reception_group_items')->where('unload_reception_group_id', $group->id)->delete());
    ursfTriggerRejects(fn () => DB::table('unload_reception_groups')->where('id', $group->id)->delete());
    ursfTriggerRejects(fn () => DB::table('unload_receptions')->where('id', $reception->id)->delete());

    expect($reception->groups()->count())->toBe(1);
});

test('T3: con la recepción OPEN los grupos se recalculan (se borran y se crean) como siempre', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $group = $reception->groups()->sole();

    DB::table('unload_reception_group_items')->where('unload_reception_group_id', $group->id)->delete();
    DB::table('unload_reception_groups')->where('id', $group->id)->delete();

    expect($reception->groups()->count())->toBe(0);
});

test('T4: el servicio rechaza external-close en una recepción PLATFORM (403), aunque se llame directo', function () {
    $reception = ursfDeclared($this);

    expect(fn () => UnloadReceptionService::externalClose($this->m->route->fresh(), $this->m->unload->fresh(), $reception->version, [], $this->s->driverUser))
        ->toThrow(HttpException::class);

    expect($reception->fresh()->status)->toBe(UnloadReception::STATUS_DECLARED);
});

test('T5: el listado de la Fase 5 no expone la instantánea de un MDE de recorrido', function () {
    ursfWeighed($this);

    $rows = $this->actingAs($this->r->plantUser())->getJson('/api/admin/manifest-unloads')->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->not->toHaveKey('content_snapshot');
});

test('T6: la descarga de un comprobante va con nosniff y CSP sandbox', function () {
    $this->r->markAsReference($this->s->gestor);
    $reception = ursfDeclared($this, 200);
    $fileId = $this->r->uploadReceipt($reception)->assertCreated()->json('file.id');

    $response = $this->actingAs($this->s->driverUser)->get("/api/admin/files/{$fileId}/download")->assertOk();

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe('sandbox');
});

test('T7: weigh exige el recorrido En ruta y la parada pendiente (422)', function () {
    $reception = ursfDeclared($this);

    $this->m->unload->forceFill(['execution_status' => TransportRouteStop::STATUS_SKIPPED])->save();
    $this->r->weigh($reception)->assertUnprocessable()->assertJsonValidationErrors('stop');
    $this->m->unload->forceFill(['execution_status' => TransportRouteStop::STATUS_PENDING])->save();

    $this->m->route->forceFill(['transport_status_id' => CollectionRouteEditor::statusId('FIN')])->save();
    $this->r->weigh($reception)->assertUnprocessable()->assertJsonValidationErrors('status');

    expect($reception->fresh()->status)->toBe(UnloadReception::STATUS_DECLARED);
});

test('T8: con varios roles que tratan residuos, la tolerancia sale del rol principal', function () {
    $other = BusinessRole::factory()->create(['code' => 'GESTOR_2', 'can_treat_waste' => true, 'is_active' => true]);
    OrganizationBusinessRole::query()->where('organization_id', $this->s->gestor->id)->update(['is_primary_role' => false, 'unload_tolerance_percent' => '9.00']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $this->s->gestor->id, 'business_role_id' => $other->id, 'assigned_at' => now(),
        'is_active' => true, 'is_primary_role' => true, 'operates_in_platform' => true, 'unload_tolerance_percent' => '1.00',
    ]);

    expect(UnloadTolerance::configuredFor($this->s->gestor->id))->toBe('1.00')
        ->and($this->s->gestor->fresh()->load('businessRoles')->gestorUnloadTolerancePercent())->toBe('1.00');
});

test('N3: en EXTERNAL el peso recibido figura como declarado por el transportador; en PLATFORM, por la planta', function () {
    $platform = ursfWeighed($this);
    $this->r->show($platform)->assertOk()->assertJsonPath('reception.received_weight_declared_by', 'PLANT');
    $this->r->openReception($this->m->unload)->assertOk()->assertJsonPath('reception.received_weight_declared_by', 'PLANT');
});

test('N3: en EXTERNAL, recurso del transportador y listado de Logística dicen CARRIER', function () {
    $this->r->markAsReference($this->s->gestor);
    $reception = ursfDeclared($this, 200);
    $this->r->uploadReceipt($reception)->assertCreated();

    $this->r->externalClose($this->m->unload)->assertOk()->assertJsonPath('reception.received_weight_declared_by', 'CARRIER');
    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/unload-receptions?side=carrier')->assertOk()
        ->assertJsonPath('data.0.received_weight_declared_by', 'CARRIER');
});
