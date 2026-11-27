<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Notifications\CertificateAvailableNotification;
use App\Notifications\CollectionScheduleNotification;
use App\Services\Notifications\InboxNotifier;
use App\Services\OrganizationNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Spec 023 (T007; research R3; FR-004, FR-008, FR-009): la bandeja usa el
// texto vigente de la plantilla; si falla, el texto por defecto. El correo
// nunca depende de esta configuración (Clarification 14 y 15).

beforeEach(fn () => nt23Seed());

function nt23CertificateNotification(): CertificateAvailableNotification
{
    return new CertificateAvailableNotification([
        'uuid' => '9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60', 'certificate_code' => 'CER-2026-000001', 'service_request_code' => 'SR-1',
        'generator' => 'Generador Sur', 'branch' => 'Planta', 'gestor' => 'Gestor Norte', 'issued_at' => '2026-11-20T10:00:00Z', 'version_number' => 1,
    ]);
}

function nt23EditTemplate(string $code, string $title, string $body): void
{
    NotificationEvent::query()->where('code', $code)->firstOrFail()->template->forceFill(['title' => $title, 'body' => $body, 'version' => 2])->save();
}

test('spec 023 FR-009: tras la migración el texto de la bandeja es idéntico al de la spec 022', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    $event = NotificationEvent::query()->where('code', 'certificate.available')->firstOrFail();

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    $row = InboxNotification::query()->where('user_id', $user->id)->sole();
    expect($row->title)->toBe($event->default_title)
        ->and($row->body)->toBe('Ya puede consultar el certificado CER-2026-000001 de Gestor Norte.')
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RENDER_FAILED')->exists())->toBeFalse();
});

test('spec 023 FR-004: la bandeja usa el texto vigente de la plantilla', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    nt23EditTemplate('certificate.available', 'Nuevo certificado {certificate_code}', '{gestor} dejó listo el certificado {certificate_code}.');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    $row = InboxNotification::query()->where('user_id', $user->id)->sole();
    expect($row->title)->toBe('Nuevo certificado CER-2026-000001')
        ->and($row->body)->toBe('Gestor Norte dejó listo el certificado CER-2026-000001.');
});

test('spec 023 FR-004: las notificaciones que ya estaban en la bandeja no cambian', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification('certificate.available:abc:v1'));

    nt23EditTemplate('certificate.available', 'Otro título', 'Otro cuerpo');

    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->title)->toBe('Certificado disponible');
});

test('spec 023 FR-008: una variable que el aviso ya no ofrece usa el texto por defecto y queda registrado, sin afectar la entrega', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    nt23EditTemplate('certificate.available', 'Hola {placa}', 'Cuerpo');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->title)->toBe('Certificado disponible');
    $log = SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RENDER_FAILED')->sole();
    expect($log->metadata['event_code'])->toBe('certificate.available')
        ->and($log->metadata['reason'])->toBe('UNKNOWN_VARIABLE')
        ->and(json_encode($log->metadata))->not->toContain('placa');
});

test('spec 023 FR-008: un parámetro faltante usa el texto por defecto', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    // `generator` no es parámetro de certificate.available: simula un toInbox() que dejó de enviarlo.
    NotificationEvent::query()->where('code', 'certificate.available')->update(['exposed_variables' => DB::raw("'[{\"name\":\"certificate_code\",\"description\":\"d\",\"example\":\"e\"},{\"name\":\"generator\",\"description\":\"d\",\"example\":\"e\"}]'::jsonb")]);
    nt23EditTemplate('certificate.available', 'De {generator}', 'Cuerpo');

    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());

    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->title)->toBe('Certificado disponible')
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RENDER_FAILED')->sole()->metadata['reason'])->toBe('MISSING_PARAMETER');
});

test('spec 023 FR-004 Clarification 14: el correo no cambia cuando se edita el texto de la bandeja', function () {
    Notification::fake();
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    $before = nt23CertificateNotification()->toMail($user);
    nt23EditTemplate('certificate.available', 'Texto nuevo {certificate_code}', 'Cuerpo nuevo');

    OrganizationNotifier::notify($organization->id, 'certificates.read', nt23CertificateNotification());

    Notification::assertSentTo($user, CertificateAvailableNotification::class, function (CertificateAvailableNotification $notification) use ($user, $before) {
        $mail = $notification->toMail($user);

        return $mail->subject === $before->subject && $mail->render()->toHtml() === $before->render()->toHtml();
    });
    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->title)->toBe('Texto nuevo CER-2026-000001');
});

test('spec 023 plan: la plantilla se carga una vez por evento, no por destinatario', function () {
    $organization = Organization::factory()->create();
    foreach (range(1, 5) as $ignored) {
        inboxUserWithPermission($organization, 'certificates.read');
    }

    DB::enableQueryLog();
    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());
    $templateQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "notification_templates"'))->count();
    DB::disableQueryLog();

    expect($templateQueries)->toBe(1)
        ->and(InboxNotification::query()->count())->toBe(5);
});

test('spec 023 FR-008 (revisión de código 2): con el texto sin editar, un armado demasiado largo se recorta como en la 022 y no registra fallo', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'service_requests.read');
    $services = collect(range(1, 60))->map(fn (int $i) => ['service_request_id' => $i, 'request_code' => sprintf('SR-23-%08d', $i)])->all();
    $notification = new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REASSIGNED, ['services' => $services, 'carrier_name' => 'Transportes Verdes']);
    $event = NotificationEvent::query()->where('code', 'collection.reassigned')->firstOrFail();
    $expected = $notification->toInbox()->renderBody($event->default_body);

    InboxNotifier::deliverToOrganization($organization->id, 'service_requests.read', $notification);

    $row = InboxNotification::query()->where('user_id', $user->id)->sole();
    expect($row->body)->toBe($expected)
        ->and(mb_strlen($row->body))->toBe(500)
        ->and($row->body)->toEndWith('…')
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RENDER_FAILED')->exists())->toBeFalse();
});

test('spec 023 FR-008 (revisión de código 2): con el texto editado, el mismo armado largo usa el default y sí registra fallo', function () {
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'service_requests.read');
    $services = collect(range(1, 60))->map(fn (int $i) => ['service_request_id' => $i, 'request_code' => sprintf('SR-23-%08d', $i)])->all();
    $notification = new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REASSIGNED, ['services' => $services, 'carrier_name' => 'Transportes Verdes']);
    nt23EditTemplate('collection.reassigned', 'Cambio en la recolección', 'Nuevo transporte para: {request_codes}.');

    InboxNotifier::deliverToOrganization($organization->id, 'service_requests.read', $notification);

    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->body)->toStartWith('Cambió el transporte de la recolección de:')
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RENDER_FAILED')->sole()->metadata['reason'])->toBe('TOO_LONG');
});
