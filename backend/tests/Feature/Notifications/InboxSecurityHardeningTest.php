<?php

use App\Models\Conciliation;
use App\Models\InboxNotification;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ManifestLoadDeliveryService;
use App\Services\Notifications\InboxNotifier;
use App\Services\Notifications\InboxQuery;
use App\Services\PlantReceptionScheduleService;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ConciliationScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 022 (T022, revisión de seguridad; Clarifications 19 y 20, FR-007,
// FR-015): correcciones H1–H4 de la entrega a la bandeja.

beforeEach(function () {
    Notification::fake();
    $this->seed(NotificationEventSeeder::class);
});

/** Retira todos los roles del usuario (su permiso deja de estar vigente). */
function inboxRevokeRoles(User $user): void
{
    UserRole::query()->where('user_id', $user->id)->update(['is_active' => false]);
}

function inboxVisibleCodes(User $user): array
{
    return InboxQuery::visibleTo($user->fresh())->with('event')->get()->map(fn (InboxNotification $row) => $row->event->code)->all();
}

test('spec 022 T022 H1: deliverToEmails y deliver descartan a los usuarios fuera de las organizaciones esperadas', function () {
    $participant = Organization::factory()->create();
    $foreign = Organization::factory()->create();
    $inside = User::factory()->create(['tenant_organization_id' => $participant->id, 'email' => 'dentro@participante.test']);
    $outside = User::factory()->create(['tenant_organization_id' => $foreign->id, 'email' => 'fuera@ajena.test']);

    InboxNotifier::deliverToEmails(['dentro@participante.test', 'fuera@ajena.test'], inboxTestNotification('certificate.available:a:v1'), expectedOrganizationIds: [$participant->id]);
    InboxNotifier::deliver(inboxTestNotification('certificate.available:b:v1'), [$inside, $outside], expectedOrganizationIds: [$participant->id]);
    InboxNotifier::deliver(inboxTestNotification('certificate.available:c:v1'), [$outside], expectedOrganizationIds: []);

    expect(InboxNotification::query()->where('user_id', $inside->id)->count())->toBe(2)
        ->and(InboxNotification::query()->where('user_id', $outside->id)->exists())->toBeFalse();
});

test('spec 022 T022 H1 Clarification 19: la dirección del conductor que coincide con un usuario de una organización ajena no deja fila en la cita; los usuarios del destinatario sí', function () {
    $s = CollectionRouteScenario::make($this);
    $plantUser = actorWithSeededRoles(['OPERACIONES'], $s->gestor->id);
    $foreignUser = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id, 'email' => 'compartido@ajena.test']);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();
    $s->driver->person->forceFill(['email' => 'COMPARTIDO@ajena.test', 'is_active' => true])->save();
    $schedule = PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $unloadRequest->receiving_branch_id,
        'scheduled_start_at' => now()->addDays(2)->setTime(13, 0), 'scheduled_end_at' => now()->addDays(2)->setTime(14, 0),
    ]);

    PlantReceptionScheduleService::notify($schedule->fresh(), $plantUser);

    expect(InboxNotification::query()->where('user_id', $foreignUser->id)->exists())->toBeFalse()
        ->and(InboxNotification::query()->where('user_id', $s->generatorAUser->id)->where('event_key', 'like', 'reception.scheduled:%')->exists())->toBeTrue();
});

test('spec 022 T022 H1 Clarification 19: el destinatario con usuario recibe el manifiesto en su cuenta aunque su dirección haya cambiado', function () {
    Storage::fake('manifests');
    $m = ManifestLoadScenario::make($this);
    $signed = $m->signBoth($m->collect($m->pickupA));
    $recipient = ManifestLoadDeliveryRecipient::query()->whereNotNull('user_id')->firstOrFail();
    User::query()->whereKey($recipient->user_id)->update(['email' => 'nueva.direccion@generador.test']);
    InboxNotification::query()->delete();

    // La bandeja va por `user_id`, no por la dirección guardada en el envío.
    ManifestLoadDeliveryService::resend($signed->fresh(), $m->s->gestorUser, $recipient);

    expect(InboxNotification::query()->where('user_id', $recipient->user_id)->where('event_key', "manifest_load.signed:{$signed->id}")->exists())->toBeTrue();
});

test('spec 022 T022 H1 Clarification 19: la dirección del firmante que coincide con un usuario de una organización ajena no deja fila del manifiesto', function () {
    Storage::fake('manifests');
    $m = ManifestLoadScenario::make($this);
    $foreignUser = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id, 'email' => 'firmante@ajena.test']);
    $signer = $m->contactOf($m->s->generatorA->id, ['email' => 'Firmante@Ajena.test', 'is_active' => true]);

    $signed = $m->signBoth($m->collect($m->pickupA), $signer);

    expect(ManifestLoadDeliveryRecipient::query()->whereRaw('LOWER(email) = ?', ['firmante@ajena.test'])->exists())->toBeTrue()
        ->and(InboxNotification::query()->where('user_id', $foreignUser->id)->exists())->toBeFalse();

    $userRecipients = ManifestLoadDeliveryRecipient::query()->whereNotNull('user_id')->pluck('user_id')->unique();
    expect($userRecipients)->not->toBeEmpty();
    foreach ($userRecipients as $userId) {
        expect(InboxNotification::query()->where('user_id', $userId)->where('event_key', "manifest_load.signed:{$signed->id}")->exists())->toBeTrue();
    }
});

/** Abre la conciliación con la propuesta de `carrierLogistics` y devuelve su uuid. */
function inboxProposeConciliation(ConciliationScenario $c, $test): string
{
    return $test->actingAs($c->carrierLogistics)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $c->outOfToleranceGroup->id, 'quantity_kg' => '95.5', 'reason' => 'Motivo',
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.uuid');
}

function inboxAcceptConciliation(ConciliationScenario $c, $test, string $uuid): void
{
    $test->actingAs($c->receiverOperations)->postJson("/api/admin/conciliations/{$uuid}/accept", [
        'proposal_uuid' => Conciliation::query()->where('uuid', $uuid)->sole()->pendingProposal()->sole()->uuid,
    ])->assertOk();
}

test('spec 022 T022 H1: el proponente que cambió de organización no recibe la conciliación acordada; la recibe su organización por permiso', function () {
    Storage::fake(config('filesystems.default'));
    $c = ConciliationScenario::make($this);
    $uuid = inboxProposeConciliation($c, $this);

    $c->carrierLogistics->forceFill(['tenant_organization_id' => Organization::factory()->create()->id])->save();
    inboxAcceptConciliation($c, $this, $uuid);

    expect(InboxNotification::query()->where('user_id', $c->carrierLogistics->id)->whereHas('event', fn ($q) => $q->where('code', 'conciliation.agreed'))->exists())->toBeFalse();
    $orgRow = InboxNotification::query()->where('user_id', $c->carrierAdmin->id)->whereHas('event', fn ($q) => $q->where('code', 'conciliation.agreed'))->first();
    expect($orgRow?->permission_code)->toBe('conciliations.manage')
        ->and($orgRow?->tenant_organization_id)->toBe($c->carrier->id);
});

test('spec 022 T022 H2a: la conciliación acordada guarda conciliations.manage; con el permiso retirado no se ve ni cuenta', function () {
    Storage::fake(config('filesystems.default'));
    $c = ConciliationScenario::make($this);
    $uuid = inboxProposeConciliation($c, $this);
    inboxAcceptConciliation($c, $this, $uuid);

    $agreed = InboxNotification::query()->where('user_id', $c->carrierLogistics->id)->whereHas('event', fn ($q) => $q->where('code', 'conciliation.agreed'))->sole();
    expect($agreed->permission_code)->toBe('conciliations.manage')
        ->and(inboxVisibleCodes($c->carrierLogistics))->toContain('conciliation.agreed');

    inboxRevokeRoles($c->carrierLogistics);

    expect(inboxVisibleCodes($c->carrierLogistics))->not->toContain('conciliation.agreed')
        ->and(InboxQuery::unreadCount($c->carrierLogistics->fresh()))->toBe(0);
});

test('spec 022 T022 H2b: los avisos unload_request.* guardan unload_requests.read y dejan de verse al retirar el rol; crew.* siguen sin permiso', function () {
    $s = CollectionRouteScenario::make($this);
    $plantAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $s->gestor->id);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));

    $this->actingAs($s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->fresh()->version, 'transport_personnel_id' => $s->otherDriver->id, 'reason' => 'Cambio',
    ])->assertOk();

    $row = InboxNotification::query()->where('user_id', $plantAdmin->id)->whereHas('event', fn ($q) => $q->where('code', 'unload_request.resources_changed'))->sole();
    expect($row->permission_code)->toBe('unload_requests.read')
        ->and(inboxVisibleCodes($plantAdmin))->toContain('unload_request.resources_changed')
        ->and(InboxNotification::query()->where('user_id', $s->otherDriverUser->id)->whereHas('event', fn ($q) => $q->where('code', 'crew.assigned'))->value('permission_code'))->toBeNull();

    inboxRevokeRoles($plantAdmin);

    expect(inboxVisibleCodes($plantAdmin))->not->toContain('unload_request.resources_changed');
});

test('spec 022 T022 H2b: el residuo adicional guarda unload_requests.read y deja de verse al retirar el rol', function () {
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $m = ManifestLoadScenario::make($this);
    $s = $m->s;
    $unloadRequest = UnloadRequest::query()->findOrFail($m->unload->fresh()->unload_request_id);
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'), 'decided_at' => now()])->save();
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $s->gestor->id);
    $approval = AdditionalWaste::approval($s, $s->generatorA);

    AdditionalWaste::add($this, $s->gestorUser, $m->pickupA, $approval->id, $m->unload->id)->assertCreated();

    $row = InboxNotification::query()->where('user_id', $admin->id)->whereHas('event', fn ($q) => $q->where('code', 'collection.additional_waste'))->sole();
    expect($row->permission_code)->toBe('unload_requests.read')
        ->and(inboxVisibleCodes($admin))->toContain('collection.additional_waste');

    inboxRevokeRoles($admin);

    expect(inboxVisibleCodes($admin))->not->toContain('collection.additional_waste');
    Carbon::setTestNow();
});

test('spec 022 T022 H3: un error de PostgreSQL al resolver los destinatarios no aborta la transacción del llamador y el correo sale', function () {
    Exceptions::fake();
    $organization = Organization::factory()->create();
    $mail = new class extends BaseNotification
    {
        public function via(object $notifiable): array
        {
            return ['mail'];
        }
    };

    DB::transaction(function () use ($organization, $mail) {
        $organization->forceFill(['observations' => 'antes de la bandeja'])->save();
        // Fuerza un error real de PostgreSQL (columna inexistente) en la
        // resolución por dirección. Sin savepoint, la transacción quedaría
        // abortada y el UPDATE siguiente fallaría.
        DB::statement('ALTER TABLE users RENAME COLUMN email TO email_renamed_for_test');
        InboxNotifier::deliverToEmails(['alguien@generador.test'], inboxTestNotification());
        DB::statement('ALTER TABLE users RENAME COLUMN email_renamed_for_test TO email');
        $organization->forceFill(['observations' => 'después de la bandeja'])->save();
        Notification::route('mail', 'alguien@generador.test')->notify($mail);
    });

    Exceptions::assertReported(QueryException::class);
    expect($organization->fresh()->observations)->toBe('después de la bandeja');
    Notification::assertSentOnDemand($mail::class);
});
