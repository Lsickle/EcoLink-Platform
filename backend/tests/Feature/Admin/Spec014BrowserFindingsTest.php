<?php

use App\Models\ManifestLoad;
use App\Models\OrganizationContact;
use App\Models\Person;
use App\Models\TransportPersonnel;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportStatus;
use App\Models\User;
use App\Notifications\UserInvitationNotification;
use App\Services\ManifestLoadPdfRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (T061a): hallazgos de backend de la prueba en navegador
// (2026-11-13) -- B1, I1, M5 (aclaración 41), M7 y M9.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->conductor = sbfLinked($this->m->s->driver);
});

afterEach(fn () => Carbon::setTestNow());

function sbfLinked(TransportPersonnel $personnel): User
{
    return $personnel->fresh()->user ?? CollectionRouteScenario::crewAccount($personnel);
}

function sbfSearch($test, User $actor, int $scheduleId, string $q = 'Ana')
{
    return $test->actingAs($actor)->getJson("/api/admin/organizations/contacts/search?q={$q}&transport_schedule_id={$scheduleId}");
}

function sbfPost($test, User $actor, TransportRouteStop $stop, string $action, int $version, array $body = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$test->m->route->id}/stops/{$stop->id}/{$action}", ['expected_version' => $version, ...$body]);
}

// --- B1: contactos del Generador para la tripulación asignada -------------

test('B1: el Conductor asignado (sin contacts.read) busca solo los contactos activos del Generador de esa programación', function () {
    $s = $this->m->s;
    $inactive = Person::factory()->create(['first_name' => 'Ana', 'last_name' => 'Revocada']);
    OrganizationContact::factory()->create(['organization_id' => $s->generatorA->id, 'contact_id' => $inactive->id, 'is_active' => false]);
    $otherGenerator = $this->m->contactOf($s->generatorB->id, ['first_name' => 'Ana', 'last_name' => 'OtroGenerador']);
    $carrierContact = $this->m->contactOf($s->gestor->id, ['first_name' => 'Ana', 'last_name' => 'DelGestor']);

    expect($this->conductor->hasPermission('contacts.read'))->toBeFalse();

    $ids = collect(sbfSearch($this, $this->conductor, $this->m->pickupA->transport_schedule_id)->assertOk()->json('data'))->pluck('id');

    expect($ids->all())->toBe([$this->m->contactA->id])
        ->not->toContain($inactive->id)
        ->not->toContain($otherGenerator->id)
        ->not->toContain($carrierContact->id);

    // El auxiliar del mismo recorrido también.
    sbfSearch($this, sbfLinked($s->assistant), $this->m->pickupA->transport_schedule_id)->assertOk();
});

test('B1: la tripulación no asignada, la de otra organización o una programación ajena -> 403; sin programación -> 403', function () {
    $s = $this->m->s;
    $scheduleId = $this->m->pickupA->transport_schedule_id;

    sbfSearch($this, sbfLinked($s->otherDriver), $scheduleId)->assertForbidden();
    sbfSearch($this, sbfLinked($s->subgestorDriver), $scheduleId)->assertForbidden();

    // Programación del mismo Gestor en la que el conductor no está.
    $foreign = TransportSchedule::factory()->create([
        'organization_id' => $s->gestor->id,
        'source_branch_id' => $s->branchA->id,
        'transport_personnel_id' => $s->otherDriver->id,
        'transport_status_id' => TransportStatus::query()->where('code', 'CONF')->value('id'),
    ]);
    sbfSearch($this, $this->conductor, $foreign->id)->assertForbidden();
    sbfSearch($this, $this->conductor, 999999999)->assertForbidden();

    $this->actingAs($this->conductor)->getJson('/api/admin/organizations/contacts/search?q=Ana')->assertForbidden();
});

test('B1: el Conductor de una programación suelta (sin recorrido) busca los contactos de su Generador', function () {
    $s = $this->m->s;
    $loose = TransportSchedule::factory()->create([
        'organization_id' => $s->gestor->id,
        'source_branch_id' => $s->branchA->id,
        'transport_personnel_id' => $s->driver->id,
        'transport_status_id' => TransportStatus::query()->where('code', 'CONF')->value('id'),
    ]);

    $ids = collect(sbfSearch($this, $this->conductor, $loose->id)->assertOk()->json('data'))->pluck('id');
    expect($ids->all())->toBe([$this->m->contactA->id]);

    sbfSearch($this, sbfLinked($s->otherDriver), $loose->id)->assertForbidden();
});

// --- I1: llegada/salida desde una pestaña desactualizada ------------------

test('I1: llegada desde una pestaña desactualizada -> 422 ALREADY_RECORDED con la hora, no 409', function () {
    Carbon::setTestNow('2026-11-13 15:42:00'); // 10:42 en Bogotá
    $stale = $this->m->route->fresh()->version;
    sbfPost($this, $this->conductor, $this->m->pickupA, 'arrive', $stale)->assertOk();
    Carbon::setTestNow('2026-11-13 15:50:00');

    $response = sbfPost($this, $this->m->s->gestorUser, $this->m->pickupA, 'arrive', $stale)->assertUnprocessable()
        ->assertJsonPath('code', 'ALREADY_RECORDED')
        ->assertJsonPath('recorded_at', '2026-11-13T15:42:00.000000Z');

    expect($response->json('errors.stop.0'))->toContain('10:42')
        ->and(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->count())->toBe(1);
});

test('I1: llegada y salida válidas con una versión vieja -> 200 (el servicio valida el estado real)', function () {
    $stale = $this->m->route->fresh()->version;
    sbfPost($this, $this->conductor, $this->m->pickupA, 'arrive', $stale)->assertOk();

    sbfPost($this, $this->conductor, $this->m->pickupB, 'arrive', $stale)->assertOk();
    sbfPost($this, $this->conductor, $this->m->pickupB, 'not-collected', $this->m->route->fresh()->version, ['reason' => 'Sede cerrada'])->assertOk();
    sbfPost($this, $this->conductor, $this->m->pickupB, 'depart', $stale)->assertOk();

    // Con versión vieja tampoco se salta el orden estricto (sigue siendo 422).
    sbfPost($this, $this->conductor, $this->m->pickupA, 'depart', $stale)->assertUnprocessable()->assertJsonPath('code', 'OUTCOME_REQUIRED');
    sbfPost($this, $this->conductor, $this->m->pickupB, 'depart', $stale)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');
});

test('I1: la salida del inicio desde una pestaña desactualizada -> 422 ALREADY_RECORDED; el resto de acciones siguen con 409', function () {
    $stale = $this->m->route->fresh()->version - 1;

    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$this->m->route->id}/start", ['expected_version' => $stale])
        ->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED')->assertJsonStructure(['recorded_at']);

    sbfPost($this, $this->conductor, $this->m->pickupA, 'arrive', $this->m->route->fresh()->version)->assertOk();
    sbfPost($this, $this->conductor, $this->m->pickupA, 'collect', $stale, ['items' => $this->m->items($this->m->pickupA)])->assertStatus(409);
});

// --- M5 / aclaración 41: rótulo de la hora en el reemplazo -----------------

test('M5 / aclaración 41: el PDF del reemplazo rotula "Hora de recolección"; el original, "Hora de generación del manifiesto"', function () {
    $snapshot = $this->m->collect($this->m->pickupA)->content_snapshot;

    $original = ManifestLoadPdfRenderer::renderHtml($snapshot, [], str_repeat('a', 64));
    $replacement = ManifestLoadPdfRenderer::renderHtml($snapshot, [], str_repeat('a', 64), isReplacement: true);

    expect($original)->toContain('Hora de generación del manifiesto')->not->toContain('Hora de recolección<')
        ->and($replacement)->toContain('Hora de recolección<')->not->toContain('Hora de generación del manifiesto');
});

test('M5 / aclaración 41: el detalle expone is_replacement', function () {
    $generated = $this->m->collect($this->m->pickupA);
    $route = $this->m->route->fresh();
    $response = $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version, 'reason' => 'Pesaje corregido', 'items' => $this->m->items($this->m->pickupA, 0.5),
    ])->assertOk();
    $replacement = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$replacement->id}")->assertOk()
        ->assertJsonPath('manifest_load.is_replacement', true);
    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$generated->id}")->assertOk()
        ->assertJsonPath('manifest_load.is_replacement', false);
});

// --- M7: mensaje del 403 cuando ve el recorrido pero no tiene la acción ----

test('M7: el Conductor ve el recorrido; las acciones que su rol no tiene -> 403 "No tiene permiso para esta acción."', function () {
    $route = $this->m->route;
    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();
    $checkpointId = TransportRouteCheckpoint::query()->where('transport_route_id', $route->id)->value('id');
    $version = $route->fresh()->version;
    $denied = 'No tiene permiso para esta acción.';

    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/checkpoints/{$checkpointId}/void", ['expected_version' => $version, 'reason' => 'Error de marca'])
        ->assertForbidden()->assertJsonPath('message', $denied);
    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/additional-wastes")
        ->assertForbidden()->assertJsonPath('message', $denied);
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/additional-wastes", ['expected_version' => $version, 'waste_treatment_approval_id' => 1, 'unload_stop_id' => $this->m->unload->id])
        ->assertForbidden()->assertJsonPath('message', $denied);
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/additional-wastes/1/withdraw", ['expected_version' => $version, 'reason' => 'No va'])
        ->assertForbidden()->assertJsonPath('message', $denied);
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", ['expected_version' => $version, 'reason' => 'Pesaje', 'items' => []])
        ->assertForbidden()->assertJsonPath('message', $denied);
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/cancel", ['expected_version' => $version, 'reason' => 'No va'])
        ->assertForbidden()->assertJsonPath('message', $denied);
});

test('M7: quien no ve el recorrido sigue recibiendo "No tiene acceso a este recorrido."', function () {
    $route = $this->m->route;
    $checkpointId = TransportRouteCheckpoint::query()->where('transport_route_id', $route->id)->value('id');

    foreach ([sbfLinked($this->m->s->otherDriver), $this->m->s->subgestorUser] as $actor) {
        $this->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/checkpoints/{$checkpointId}/void", ['expected_version' => 1, 'reason' => 'Error de marca'])
            ->assertForbidden()->assertJsonPath('message', 'No tiene acceso a este recorrido.');
        sbfPost($this, $actor, $this->m->pickupA, 'arrive', 1)
            ->assertForbidden()->assertJsonPath('message', 'No tiene acceso a este recorrido.');
    }
});

// --- M9: vencimiento de la invitación en hora de Bogotá -------------------

test('M9: el correo de invitación muestra el vencimiento en hora de Bogotá, sin cambiar el instante', function () {
    $expiresAt = Carbon::parse('2026-11-21 00:46:00', 'UTC');
    $notification = new UserInvitationNotification('token-abc', $expiresAt);

    $html = (string) $notification->toMail(new User)->render();

    expect($html)->toContain('20/11/2026 19:46')->not->toContain('21/11/2026 00:46')
        ->and($expiresAt->timezoneName)->toBe('UTC')
        ->and($expiresAt->format('d/m/Y H:i'))->toBe('21/11/2026 00:46');
});
