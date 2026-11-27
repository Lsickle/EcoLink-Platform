<?php

use App\Jobs\WriteInboxNotifications;
use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\Notifications\InboxNotifier;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

// Spec 022 (T006, research R2 y R3; FR-003, FR-004, FR-007): el notificador
// resuelve destinatarios y encola un INSERT en lote idempotente.

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
});

test('spec 022 FR-007: entrega a todos los usuarios activos de la organización con el permiso, también con correo placeholder', function () {
    $organization = Organization::factory()->create();
    $withPermission = inboxUserWithPermission($organization, 'certificates.read');
    $placeholder = inboxUserWithPermission($organization, 'certificates.read', ['email' => 'carga.masiva@sin-correo.invalid']);
    $withoutPermission = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $inactive = inboxUserWithPermission($organization, 'certificates.read', ['is_active' => false]);
    $otherOrganization = inboxUserWithPermission(Organization::factory()->create(), 'certificates.read');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$withPermission->id, $placeholder->id])->sort()->values()->all());

    $row = InboxNotification::query()->where('user_id', $withPermission->id)->firstOrFail();
    expect($row->tenant_organization_id)->toBe($organization->id)
        ->and($row->permission_code)->toBe('certificates.read')
        ->and($row->title)->toBe(NotificationEvent::query()->where('code', 'certificate.available')->value('default_title'))
        ->and($row->body)->toContain('CER-2026-000001')
        ->and($row->href)->toBe('/admin/certificates/9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60')
        ->and($row->read_at)->toBeNull();

    expect(InboxNotification::query()->whereIn('user_id', [$withoutPermission->id, $inactive->id, $otherOrganization->id])->exists())->toBeFalse();
});

test('spec 022 FR-007: sin usuarios elegibles no se crea nada', function () {
    InboxNotifier::deliverToOrganization(Organization::factory()->create()->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 FR-003: el mismo evento procesado dos veces deja una fila por usuario', function () {
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');
    inboxUserWithPermission($organization, 'certificates.read');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());
    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->count())->toBe(2);
});

test('spec 022 FR-003: el reintento del job no duplica', function () {
    Queue::fake();
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    Queue::assertPushed(WriteInboxNotifications::class, function (WriteInboxNotifications $job) {
        expect($job->queue)->toBe('default')
            ->and($job->tries)->toBe(3)
            ->and($job->afterCommit)->toBeTrue();

        $job->handle();
        $job->handle();

        return true;
    });

    expect(InboxNotification::query()->count())->toBe(1);
});

test('spec 022 FR-007: deliver entrega a los usuarios indicados que siguen activos, sin permiso guardado', function () {
    $organization = Organization::factory()->create();
    $active = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $inactive = User::factory()->create(['tenant_organization_id' => $organization->id, 'is_active' => false]);
    $withoutTenant = User::factory()->create(['tenant_organization_id' => null]);

    InboxNotifier::deliver(inboxTestNotification(), [$active, $inactive, $withoutTenant]);

    expect(InboxNotification::query()->pluck('user_id')->all())->toBe([$active->id])
        ->and(InboxNotification::query()->value('permission_code'))->toBeNull();
});

test('spec 022 Clarification 14: deliverToEmails entrega a los usuarios activos con esa dirección, sin distinguir mayúsculas', function () {
    $organization = Organization::factory()->create();
    $user = User::factory()->create(['tenant_organization_id' => $organization->id, 'email' => 'logistica@generador.test']);
    User::factory()->create(['tenant_organization_id' => $organization->id, 'email' => 'inactiva@generador.test', 'is_active' => false]);

    InboxNotifier::deliverToEmails(['LOGISTICA@Generador.test', 'inactiva@generador.test', 'externo@otra.test'], inboxTestNotification());

    expect(InboxNotification::query()->pluck('user_id')->all())->toBe([$user->id]);
});

test('spec 022 FR-005: un tipo de aviso inactivo no crea notificaciones', function () {
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');
    // Spec 023: certificate.available nace crítico y un crítico no puede estar inactivo (CHECK).
    NotificationEvent::query()->where('code', 'certificate.available')->update(['is_active' => false, 'criticality' => 'NORMAL']);

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 FR-004: un fallo al armar el aviso se reporta y no se propaga', function () {
    Exceptions::fake();
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification(failure: new RuntimeException('boom')));

    Exceptions::assertReported(RuntimeException::class);
    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 FR-004: si el job falla definitivamente se audita INBOX_DELIVERY_FAILED sin contenido', function () {
    $job = new WriteInboxNotifications(
        notificationEventId: NotificationEvent::query()->where('code', 'certificate.available')->value('id'),
        eventCode: 'certificate.available',
        eventKey: 'certificate.available:abc:v1',
        title: 'Certificado disponible',
        body: 'CER-2026-000001 de Gestor Norte',
        entityType: 'CERTIFICATE',
        entityUuid: null,
        href: null,
        permissionCode: null,
        recipients: [['user_id' => 1, 'tenant_organization_id' => 1]],
    );

    $job->failed(new RuntimeException('detalle sensible'));

    $log = SecurityLog::query()->where('event_type', 'INBOX_DELIVERY_FAILED')->firstOrFail();
    expect($log->result)->toBe('FAILURE')
        ->and(json_encode($log->metadata))->not->toContain('detalle sensible')
        ->and(json_encode($log->metadata))->not->toContain('CER-2026-000001')
        ->and($log->metadata['event_code'])->toBe('certificate.available')
        ->and($log->metadata['recipient_count'])->toBe(1);
});

test('spec 022 FR-004: un fallo del INSERT no revierte la transacción de la acción', function () {
    $organization = Organization::factory()->create();
    inboxUserWithPermission($organization, 'certificates.read');

    DB::transaction(function () use ($organization) {
        $organization->forceFill(['observations' => 'cambio de la acción'])->save();
        InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());
    });

    expect($organization->fresh()->observations)->toBe('cambio de la acción')
        ->and(InboxNotification::query()->count())->toBe(1);
});
