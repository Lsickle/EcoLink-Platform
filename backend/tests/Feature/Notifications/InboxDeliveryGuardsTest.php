<?php

use App\Models\InboxNotification;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Notifications\CertificateAvailableNotification;
use App\Notifications\ConciliationAwaitingResponseNotification;
use App\Notifications\Contracts\InboxNotification as InboxNotificationContract;
use App\Notifications\CrewAssignmentChangedNotification;
use App\Notifications\InvitationRevokedNotification;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\PasswordResetConfirmationNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use App\Notifications\UnloadRequestResourcesChangedNotification;
use App\Notifications\UserInvitationNotification;
use App\Services\Notifications\InboxNotifier;
use App\Services\OrganizationNotifier;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;

// Spec 022 (T010, US2; FR-002, FR-003, FR-004, FR-006): guardas de la
// generación de notificaciones.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
});

test('spec 022 FR-003: el mismo evento armado dos veces (reintento del listener) deja una sola fila por usuario', function (Closure $build) {
    Notification::fake();
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');
    inboxUserWithPermission($organization, 'certificates.read');

    OrganizationNotifier::notify($organization->id, 'certificates.read', $build());
    OrganizationNotifier::notify($organization->id, 'certificates.read', $build());

    expect(InboxNotification::query()->count())->toBe(2);
})->with([
    'certificado' => fn () => new CertificateAvailableNotification(['uuid' => '5f0c2b1e-0000-4000-8000-000000000021', 'certificate_code' => 'CER-2026-000004', 'service_request_code' => null, 'generator' => null, 'branch' => null, 'gestor' => 'Gestor Norte', 'issued_at' => null, 'version_number' => 1, 'delivery_event_id' => null]),
    'conciliación' => fn () => new ConciliationAwaitingResponseNotification(['uuid' => '5f0c2b1e-0000-4000-8000-000000000019', 'reference_number' => 'CNC-2026-000003', 'route_code' => null, 'treatment' => null, 'gestor' => null, 'quantity_kg' => '1.000', 'organization' => null, 'proposal_id' => 3]),
    'solicitud' => function () {
        static $request = null;
        $request ??= WasteServiceRequest::factory()->create();

        return new ServiceRequestSubmittedNotification($request->fresh(), 'Generador Uno', 1);
    },
]);

test('spec 022 FR-006: invitaciones, revocación de invitación y códigos o confirmaciones de contraseña no son de bandeja', function () {
    foreach ([UserInvitationNotification::class, InvitationRevokedNotification::class, PasswordRecoveryCodeNotification::class, PasswordResetConfirmationNotification::class] as $class) {
        expect(is_subclass_of($class, InboxNotificationContract::class))->toBeFalse("{$class} no debe ir a la bandeja");
    }
});

test('spec 022 FR-005: todas las demás notificaciones de app/Notifications son de bandeja', function () {
    $excluded = ['UserInvitationNotification', 'InvitationRevokedNotification', 'PasswordRecoveryCodeNotification', 'PasswordResetConfirmationNotification'];

    $classes = collect(File::files(app_path('Notifications')))
        ->map(fn ($file) => $file->getFilenameWithoutExtension())
        ->filter(fn (string $name) => str_ends_with($name, 'Notification') && ! in_array($name, $excluded, true))
        ->map(fn (string $name) => "App\\Notifications\\{$name}")
        ->filter(fn (string $class) => ! (new ReflectionClass($class))->isAbstract());

    // 24 desde la spec 027: + StorageSpaceLevelReachedNotification.
    expect($classes)->toHaveCount(24);
    foreach ($classes as $class) {
        expect(is_subclass_of($class, InboxNotificationContract::class))->toBeTrue("{$class} debe ir a la bandeja");
    }
});

test('spec 022 FR-006: la recuperación de contraseña no deja nada en la bandeja', function () {
    Notification::fake();
    $user = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);

    $this->postJson('/api/password/forgot', ['email' => $user->email])->assertSuccessful();

    Notification::assertSentTo($user, PasswordRecoveryCodeNotification::class);
    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 FR-002: los avisos directos no llevan nombres de personas, placas ni motivos', function (Closure $build) {
    $user = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);

    InboxNotifier::deliver($build(), [$user]);

    $row = InboxNotification::query()->sole();
    expect($row->title.' '.$row->body)->not->toContain('Ana Pérez')
        ->and($row->title.' '.$row->body)->not->toContain('Juan Conductor')
        ->and($row->title.' '.$row->body)->not->toContain('ABC123')
        ->and($row->title.' '.$row->body)->not->toContain('Motivo');
})->with([
    'tripulación entra' => fn () => new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::ENTERED, ['route_id' => 1, 'route_code' => 'REC-0001', 'date' => null, 'plate' => 'ABC123', 'capacity' => 'CONDUCTOR']),
    'tripulación cambia' => fn () => new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::CHANGED, ['route_id' => 1, 'route_code' => 'REC-0001', 'date' => null, 'plate' => 'ABC123', 'capacity' => 'AUXILIAR', 'changes' => ['Conductor'], 'driver' => 'Juan Conductor', 'assistant' => 'Ana Pérez']),
    'solicitud de descargue' => fn () => new UnloadRequestResourcesChangedNotification(UnloadRequestResourcesChangedNotification::EVENT_RESOURCES_CHANGED, ['unload_request_id' => 3, 'request_number' => 'SD-0003', 'plate' => 'ABC123', 'driver' => 'Juan Conductor', 'assistant' => 'Ana Pérez', 'approval' => 'APPROVED', 'has_appointment' => true]),
]);

test('spec 022 FR-004: si crear las notificaciones falla, la acción y el correo siguen y el fallo queda auditado', function () {
    Notification::fake();
    Exceptions::fake();
    scrSeedCatalogs();
    $scenario = scrScenario();
    $evaluator = scrUser($scenario['counterparty']->id, 'ADMINISTRADOR');
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION inbox_test_fail() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION 'bandeja caída'; END; $$ LANGUAGE plpgsql;
        CREATE TRIGGER inbox_test_fail BEFORE INSERT ON inbox_notifications FOR EACH ROW EXECUTE FUNCTION inbox_test_fail();
    SQL);

    $serviceRequest = scrSubmitted($scenario);

    expect($serviceRequest->serviceStatus->code)->not->toBe('DRAFT')
        ->and(InboxNotification::query()->count())->toBe(0)
        ->and(SecurityLog::query()->where('event_type', 'INBOX_DELIVERY_FAILED')->exists())->toBeTrue();
    Notification::assertSentTo($evaluator, ServiceRequestSubmittedNotification::class);
});
