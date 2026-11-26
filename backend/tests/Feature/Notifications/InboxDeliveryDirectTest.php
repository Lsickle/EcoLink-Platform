<?php

use App\Http\Controllers\Api\Admin\GeneratorGestorRelationshipController;
use App\Http\Controllers\Api\Admin\GeneratorSubgestorRelationshipController;
use App\Models\Conciliation;
use App\Models\GeneratorGestorRelationship;
use App\Models\InboxNotification;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\TransportRoute;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Services\ManifestLoadDeliveryService;
use App\Services\PlantReceptionScheduleService;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ConciliationScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 022 (T009, US2; FR-007, Clarification 14, research R2): avisos que no
// pasan por `OrganizationNotifier`: por rol, a usuario concreto, por vínculo
// y por dirección de correo. Los mismos usuarios del envío actual, sin el
// filtro de correo placeholder; por dirección, solo usuarios activos.

/** @return Collection<string, InboxNotification> notificaciones del usuario por código */
function inboxRowsOf(User $user): Collection
{
    return InboxNotification::query()->where('user_id', $user->id)->with('event')->get()->keyBy(fn (InboxNotification $row) => $row->event->code);
}

beforeEach(function () {
    Notification::fake();
    $this->seed(NotificationEventSeeder::class);
});

test('spec 022 FR-007: la reasignación del conductor deja la bandeja a la tripulación, a la planta por rol y al Generador', function () {
    $s = CollectionRouteScenario::make($this);
    $plantAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->gestor->id);
    $plantOperations = actorWithSeededRoles(['OPERACIONES'], $s->gestor->id);
    $plantOther = actorWithSeededRoles(['TECNICO_AMBIENTAL'], $s->gestor->id);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();

    $this->actingAs($s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->fresh()->version, 'transport_personnel_id' => $s->otherDriver->id, 'reason' => 'Motivo interno de Ana Pérez',
    ])->assertOk();

    $driverName = $s->otherDriver->person->full_name;
    $entered = inboxRowsOf($s->otherDriverUser)->get('crew.assigned');
    $left = inboxRowsOf($s->driverUser)->get('crew.unassigned');
    $changed = inboxRowsOf($s->assistantUser)->get('crew.changed');

    expect($entered?->href)->toBe("/admin/collection-routes/{$route->id}")
        ->and($entered?->permission_code)->toBeNull()
        ->and($entered?->body)->toBe("Lo asignaron como conductor del recorrido {$route->route_code}.")
        ->and($left?->href)->toBe('/admin/my-routes')
        ->and($changed?->body)->toContain($route->route_code)
        ->and($changed?->body)->not->toContain($driverName);

    foreach ([$s->gestorUser, $plantAdmin, $plantOperations] as $plantUser) {
        $row = inboxRowsOf($plantUser)->get('unload_request.resources_changed');
        expect($row?->href)->toBe("/admin/unload-requests/{$unloadRequest->id}")
            ->and($row?->permission_code)->toBe('unload_requests.read')
            ->and($row?->body)->toContain($unloadRequest->request_number)
            ->and($row?->body)->not->toContain($driverName);
    }
    expect(inboxRowsOf($plantOther)->has('unload_request.resources_changed'))->toBeFalse();

    $generator = inboxRowsOf($s->generatorAUser)->get('collection.reassigned');
    expect($generator?->href)->toBe("/admin/service-requests/{$s->requestA->id}")
        ->and($generator?->body)->toContain($s->requestA->request_code)
        ->and(InboxNotification::query()->pluck('body')->implode(' '))->not->toContain('Ana Pérez');
});

test('spec 022 FR-007 Clarification 16: el residuo adicional avisa por rol a LOGÍSTICA y ADMINISTRADOR de la planta, con el nombre del residuo', function () {
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $m = ManifestLoadScenario::make($this);
    $s = $m->s;
    $unloadRequest = UnloadRequest::query()->findOrFail($m->unload->fresh()->unload_request_id);
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'), 'decided_at' => now()])->save();
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $s->gestor->id);
    $operations = actorWithSeededRoles(['OPERACIONES'], $s->gestor->id);
    $approval = AdditionalWaste::approval($s, $s->generatorA);

    AdditionalWaste::add($this, $s->gestorUser, $m->pickupA, $approval->id, $m->unload->id)->assertCreated();

    foreach ([$s->gestorUser, $admin] as $plantUser) {
        $row = inboxRowsOf($plantUser)->get('collection.additional_waste');
        expect($row?->href)->toBe("/admin/unload-requests/{$unloadRequest->id}")
            ->and($row?->body)->toContain($unloadRequest->request_number)
            ->and($row?->body)->toContain($approval->waste->name);
    }
    expect(inboxRowsOf($operations)->has('collection.additional_waste'))->toBeFalse();
    Carbon::setTestNow();
});

test('spec 022 FR-007: la conciliación acordada llega a quien hizo la propuesta, no a toda su organización', function () {
    Storage::fake(config('filesystems.default'));
    $c = ConciliationScenario::make($this);
    $uuid = $this->actingAs($c->carrierLogistics)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $c->outOfToleranceGroup->id, 'quantity_kg' => '95.5', 'reason' => 'Motivo de Ana Pérez',
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.uuid');
    $conciliation = Conciliation::query()->where('uuid', $uuid)->sole();

    $awaiting = inboxRowsOf($c->receiverLogistics)->get('conciliation.awaiting_response');
    expect($awaiting?->permission_code)->toBe('conciliations.manage')
        ->and($awaiting?->href)->toBe("/admin/conciliations/{$uuid}");

    $this->actingAs($c->receiverOperations)->postJson("/api/admin/conciliations/{$uuid}/accept", [
        'proposal_uuid' => $conciliation->fresh()->pendingProposal()->sole()->uuid,
    ])->assertOk();

    $agreed = inboxRowsOf($c->carrierLogistics)->get('conciliation.agreed');
    expect($agreed?->permission_code)->toBe('conciliations.manage')
        ->and($agreed?->body)->toContain($conciliation->reference_number)
        ->and(inboxRowsOf($c->carrierAdmin)->has('conciliation.agreed'))->toBeFalse();
});

test('spec 022 FR-007: el vínculo creado avisa a los usuarios del Generador con el permiso, también con correo placeholder', function () {
    scrSeedCatalogs();
    $generator = scrOrganization('GENERATOR');
    $gestor = scrOrganization('GESTOR');
    $subgestor = scrOrganization('SUBGESTOR');
    $actor = scrUser($gestor->id);
    $reachable = scrUser($generator->id);
    $placeholder = scrUser($generator->id);
    $placeholder->forceFill(['email' => 'carga.masiva@sin-correo.invalid'])->save();

    GeneratorGestorRelationshipController::createOrReactivate($generator->id, $gestor->id, $actor);
    GeneratorSubgestorRelationshipController::createOrReactivate($generator->id, $subgestor->id, $actor);

    $relationship = GeneratorGestorRelationship::query()->where('generator_organization_id', $generator->id)->sole();
    foreach ([$reachable, $placeholder] as $user) {
        $rows = inboxRowsOf($user);
        expect($rows->has('relationship.created'))->toBeTrue();
    }
    $gestorRow = InboxNotification::query()->where('user_id', $reachable->id)->where('event_key', 'like', 'relationship.created:gestor:%')->sole();
    expect($gestorRow->href)->toBe('/admin/linked-organizations/gestores')
        ->and($gestorRow->body)->toBe("{$gestor->legal_name} se registró como su Gestor.")
        ->and($gestorRow->event_key)->toStartWith("relationship.created:gestor:{$relationship->id}:")
        ->and(InboxNotification::query()->where('user_id', $reachable->id)->where('href', '/admin/linked-organizations/subgestores')->exists())->toBeTrue()
        ->and(InboxNotification::query()->where('user_id', $actor->id)->exists())->toBeFalse();
});

test('spec 022 Clarification 14: la cita notificada llega a los usuarios activos con la dirección del destinatario; las externas no dejan fila', function () {
    $s = CollectionRouteScenario::make($this);
    $plantUser = actorWithSeededRoles(['OPERACIONES'], $s->gestor->id);
    $inactiveLogistics = actorWithSeededRoles(['LOGÍSTICA'], $s->generatorA->id);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();
    $s->driver->person->forceFill(['email' => 'conductor.externo@example.com', 'is_active' => true])->save();
    $schedule = PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $unloadRequest->receiving_branch_id,
        'scheduled_start_at' => now()->addDays(2)->setTime(13, 0), 'scheduled_end_at' => now()->addDays(2)->setTime(14, 0),
    ]);
    $inactiveLogistics->forceFill(['is_active' => false])->save();

    PlantReceptionScheduleService::notify($schedule->fresh(), $plantUser);

    $row = inboxRowsOf($s->generatorAUser)->get('reception.scheduled');
    expect($row?->href)->toBe("/admin/unload-requests/{$unloadRequest->id}")
        ->and($row?->permission_code)->toBeNull()
        ->and($row?->tenant_organization_id)->toBe($s->generatorA->id)
        ->and($row?->body)->toContain($unloadRequest->request_number)
        ->and($row?->body)->not->toContain($s->plant1->name)
        ->and(inboxRowsOf($inactiveLogistics)->has('reception.scheduled'))->toBeFalse()
        ->and(InboxNotification::query()->where('event_key', 'like', 'reception.scheduled:%')->whereIn('user_id', User::query()->where('email', 'conductor.externo@example.com')->pluck('id'))->exists())->toBeFalse();
});

test('spec 022 Clarification 14: el manifiesto firmado llega a los usuarios activos con la dirección del destinatario y el reenvío no lo repite', function () {
    Storage::fake('manifests');
    $m = ManifestLoadScenario::make($this);
    $signed = $m->signBoth($m->collect($m->pickupA));
    $userEmails = User::query()->pluck('email')->all();
    $recipients = ManifestLoadDeliveryRecipient::query()->whereNotNull('email')->pluck('email');
    $internal = $recipients->filter(fn (string $email) => in_array(strtolower($email), $userEmails, true));

    expect($internal)->not->toBeEmpty();
    foreach ($internal as $email) {
        $user = User::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->sole();
        $row = inboxRowsOf($user)->get('manifest_load.signed');
        expect($row?->href)->toBe("/admin/manifest-loads/{$signed->id}")
            ->and($row?->body)->toContain($signed->manifest_number);
    }
    $manifestRows = fn () => InboxNotification::query()->where('event_key', "manifest_load.signed:{$signed->id}")->count();
    expect($manifestRows())->toBe($internal->map(fn (string $email) => strtolower($email))->unique()->count());

    ManifestLoadDeliveryService::resend($signed->fresh(), $m->s->gestorUser);

    expect($manifestRows())->toBe($internal->map(fn (string $email) => strtolower($email))->unique()->count());
});

test('spec 022 FR-007: un usuario de otra organización con el mismo rol no recibe los avisos de la planta', function () {
    $s = CollectionRouteScenario::make($this);
    $foreign = actorWithSeededRoles(['LOGÍSTICA'], Organization::factory()->create()->id);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));

    $this->actingAs($s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => TransportRoute::query()->findOrFail($route->id)->version, 'transport_personnel_id' => $s->otherDriver->id, 'reason' => 'Cambio',
    ])->assertOk();

    expect(inboxRowsOf($foreign)->isEmpty())->toBeTrue();
});
