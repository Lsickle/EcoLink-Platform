<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\NotificationTemplateVersion;
use App\Models\Organization;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Services\Notifications\InboxNotifier;
use Illuminate\Database\QueryException;

// Spec 023 (T016; contracts §6–§7; FR-013, FR-014; research R6): historial
// inmutable y restaurar como versión nueva.

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
});

const NT23_EVENT = '/api/admin/notification-events/certificate.available';

function nt23EditTwice(): void
{
    test()->actingAs(test()->staff)->putJson(NT23_EVENT, ['expected_version' => 1, 'title' => 'Primera {certificate_code}'])->assertOk();
    test()->actingAs(test()->staff)->putJson(NT23_EVENT, ['expected_version' => 2, 'title' => 'Segunda {certificate_code}', 'criticality' => 'NORMAL'])->assertOk();
}

test('spec 023 contracts §6 FR-013: la lista de versiones va de la más reciente a la más antigua, con usuario, motivo y qué cambió', function () {
    nt23EditTwice();
    $logistics = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $this->actingAs($this->staff)->putJson(NT23_EVENT, ['expected_version' => 3, 'role_ids' => [$logistics->id]])->assertOk();

    $data = $this->actingAs($this->staff)->getJson(NT23_EVENT.'/versions')->assertOk()->json('data');

    expect(array_column($data, 'version'))->toBe([4, 3, 2, 1])
        ->and(array_column($data, 'reason'))->toBe(['EDIT', 'EDIT', 'EDIT', 'MIGRATION'])
        ->and($data[0]['roles'])->toBe([['id' => $logistics->id, 'code' => 'LOGÍSTICA', 'name' => $logistics->name]])
        ->and($data[0]['changed_fields'])->toBe(['role_ids'])
        ->and($data[1]['title'])->toBe('Segunda {certificate_code}')
        ->and($data[1]['criticality'])->toBe('NORMAL')
        ->and($data[1]['changed_fields'])->toEqualCanonicalizing(['title', 'criticality'])
        ->and($data[1]['created_by']['name'])->not->toBeEmpty()
        ->and($data[1]['restored_from_version'])->toBeNull()
        ->and($data[3]['created_by'])->toBeNull()
        ->and($data[3]['changed_fields'])->toBe([])
        ->and($data[3]['is_active'])->toBeTrue()
        ->and($data[3])->toHaveKeys(['title', 'body', 'created_at']);
});

test('spec 023 contracts §7 FR-013: restaurar crea una versión RESTORE vigente sin borrar ninguna, y la siguiente notificación la usa', function () {
    nt23EditTwice();

    // Decisión del usuario 2026-11-26: restaurar copia solo el texto; la criticidad actual (NORMAL desde la v3) se mantiene.
    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/2/restore', ['expected_version' => 3])
        ->assertOk()
        ->assertJsonPath('data.template.version', 4)
        ->assertJsonPath('data.template.title', 'Primera {certificate_code}')
        ->assertJsonPath('data.criticality', 'NORMAL');

    $template = NotificationEvent::query()->where('code', 'certificate.available')->firstOrFail()->template;
    $restored = $template->versions()->where('version', 4)->sole();
    expect($template->versions()->count())->toBe(4)
        ->and($restored->reason)->toBe('RESTORE')
        ->and($restored->restored_from_version)->toBe(2)
        ->and($restored->title)->toBe('Primera {certificate_code}')
        ->and($restored->criticality)->toBe('NORMAL')
        ->and($restored->created_by)->toBe($this->staff->id);

    $log = SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_RESTORED')->sole();
    expect($log->metadata)->toEqual(['event_code' => 'certificate.available', 'version' => 4, 'restored_from_version' => 2])
        ->and($log->user_id)->toBe($this->staff->id);

    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');
    InboxNotifier::deliverToOrganization($organization->id, 'certificates.read', inboxTestNotification());
    expect(InboxNotification::query()->where('user_id', $user->id)->sole()->title)->toBe('Primera CER-2026-000001');
});

test('spec 023 FR-015: restaurar con una versión vieja recibe 409', function () {
    nt23EditTwice();

    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/1/restore', ['expected_version' => 2])
        ->assertStatus(409)->assertJsonPath('code', 'TEMPLATE_CHANGED');
});

test('spec 023 FR-013: restaurar una versión con una variable que ya no existe se rechaza', function () {
    nt23EditTwice();
    NotificationEvent::query()->where('code', 'certificate.available')->update(['exposed_variables' => json_encode([['name' => 'gestor', 'description' => 'd', 'example' => 'e']])]);

    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/2/restore', ['expected_version' => 3])
        ->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_VARIABLE')->assertJsonPath('variables', ['certificate_code']);
});

test('spec 023 FR-013: restaurar copia solo el texto; la activación, la criticidad y los roles actuales se mantienen', function () {
    // v1: crítico y activo, sin roles. Luego: NORMAL, inactivo y con un rol.
    $logistics = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();
    $this->actingAs($this->staff)->putJson(NT23_EVENT, ['expected_version' => 1, 'title' => 'Editado', 'criticality' => 'NORMAL', 'is_active' => false, 'role_ids' => [$logistics->id]])->assertOk();

    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/1/restore', ['expected_version' => 2])
        ->assertOk()
        ->assertJsonPath('data.template.title', 'Certificado disponible')
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.criticality', 'NORMAL')
        ->assertJsonPath('data.roles.0.id', $logistics->id);

    $restored = NotificationEvent::query()->where('code', 'certificate.available')->firstOrFail()->template->versions()->where('version', 3)->sole();
    expect($restored->reason)->toBe('RESTORE')
        ->and($restored->is_active)->toBeFalse()
        ->and($restored->criticality)->toBe('NORMAL')
        ->and($restored->role_ids)->toBe([$logistics->id]);

    $versions = $this->actingAs($this->staff)->getJson(NT23_EVENT.'/versions')->json('data');
    expect($versions[0]['changed_fields'])->toBe(['title']);
});

test('spec 023 FR-013: restaurar una versión inexistente responde 404', function () {
    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/7/restore', ['expected_version' => 1])->assertNotFound();
    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/abc/restore', ['expected_version' => 1])->assertNotFound();
});

test('spec 023 FR-016: el historial y restaurar responden 404 a quien no es staff ADMINISTRADOR', function () {
    $clientAdmin = nt23ClientAdmin();

    $this->actingAs($clientAdmin)->getJson(NT23_EVENT.'/versions')->assertNotFound();
    $this->actingAs($clientAdmin)->postJson(NT23_EVENT.'/versions/1/restore', [])->assertNotFound();
});

test('spec 023 FR-013: las versiones son inmutables', function () {
    $version = NotificationTemplateVersion::query()->firstOrFail();

    expect(fn () => $version->forceFill(['title' => 'x'])->save())->toThrow(QueryException::class);
});

test('spec 023 M2: restaurar una versión cuyo texto tiene una dirección web se rechaza', function () {
    $template = NotificationEvent::query()->where('code', 'certificate.available')->firstOrFail()->template;
    // Versión heredada anterior a la regla.
    NotificationTemplateVersion::query()->forceCreate([
        'notification_template_id' => $template->id, 'version' => 50, 'title' => 'T', 'body' => 'Entre a www.malo.co',
        'is_active' => true, 'criticality' => 'CRITICAL', 'role_ids' => [], 'reason' => 'EDIT',
    ]);

    $this->actingAs($this->staff)->postJson(NT23_EVENT.'/versions/50/restore', ['expected_version' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('errors.body.0', 'No se permiten direcciones web, correos ni dominios en el texto.');
});
