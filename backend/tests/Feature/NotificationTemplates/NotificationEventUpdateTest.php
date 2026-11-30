<?php

use App\Models\InboxNotification;
use App\Models\NotificationEvent;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\CertificateAvailableNotification;
use App\Services\OrganizationNotifier;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

// Spec 023 (T008; contracts §2–§5; FR-002, FR-003, FR-005–FR-007, FR-015,
// FR-016): detalle, edición, vista previa y notificación de prueba de un
// aviso de la bandeja, solo para el staff ADMINISTRADOR.

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
});

const NT23_BASE = '/api/admin/notification-events';

function nt23Put(User $actor, string $code, array $payload): TestResponse
{
    return test()->actingAs($actor)->putJson(NT23_BASE.'/'.$code, $payload);
}

function nt23Event(string $code): NotificationEvent
{
    return NotificationEvent::query()->where('code', $code)->firstOrFail();
}

test('spec 023 contracts §2: el detalle trae texto vigente, textos por defecto, variables, roles, límites y permisos', function () {
    $response = $this->actingAs($this->staff)->getJson(NT23_BASE.'/certificate.available')->assertOk();

    $event = nt23Event('certificate.available');
    $response->assertJsonPath('data.code', 'certificate.available')
        ->assertJsonPath('data.name', 'Certificado disponible')
        ->assertJsonPath('data.category', 'certificates')
        ->assertJsonPath('data.permission_code', 'certificates.read')
        ->assertJsonPath('data.recipient_mode', 'ORGANIZATION_PERMISSION')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.criticality', 'CRITICAL')
        ->assertJsonPath('data.template.title', $event->default_title)
        ->assertJsonPath('data.template.body', $event->default_body)
        ->assertJsonPath('data.template.version', 1)
        ->assertJsonPath('data.template.invalid_variables', [])
        ->assertJsonPath('data.defaults.title', $event->default_title)
        ->assertJsonPath('data.variables.0.name', 'certificate_code')
        ->assertJsonPath('data.variables.0.example', 'CER-2026-000001')
        ->assertJsonPath('data.roles', [])
        ->assertJsonPath('data.limits', ['title' => 200, 'body' => 500])
        ->assertJsonPath('data.permissions.manage', true);

    expect(collect($response->json('data.available_roles'))->pluck('code')->sort()->values()->all())
        ->toBe(collect(['ADMINISTRADOR', 'CONDUCTOR_AUXILIAR', 'DIRECCION_PLANTA', 'LOGÍSTICA', 'OPERACIONES', 'TECNICO_AMBIENTAL'])->sort()->values()->all())
        ->and(array_keys($response->json('data.available_roles.0')))->toBe(['id', 'code', 'name']);
});

test('spec 023 FR-016: cualquier otro actor recibe el mismo 404 que un aviso inexistente', function () {
    // Con APP_DEBUG el cuerpo trae la traza; se compara el mensaje (en producción es todo el cuerpo).
    $missing = $this->actingAs($this->staff)->getJson(NT23_BASE.'/no.existe')->assertNotFound()->json('message');
    $actors = [nt23ClientAdmin(), nt23Staff(['LOGÍSTICA']), actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id)];

    foreach ($actors as $actor) {
        expect($this->actingAs($actor)->getJson(NT23_BASE.'/certificate.available')->assertNotFound()->json('message'))->toBe($missing)
            ->and(nt23Put($actor, 'certificate.available', [])->assertNotFound()->json('message'))->toBe($missing)
            ->and($this->actingAs($actor)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => '{x}'])->assertNotFound()->json('message'))->toBe($missing)
            ->and($this->actingAs($actor)->postJson(NT23_BASE.'/certificate.available/test')->assertNotFound()->json('message'))->toBe($missing);
    }

    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 023 FR-016: el staff con solo lectura ve el detalle y la vista previa, pero no edita ni prueba', function () {
    $reader = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', 'notifications.templates.read')->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $reader->id, 'role_id' => $role->id, 'is_active' => true]);

    $this->actingAs($reader)->getJson(NT23_BASE.'/certificate.available')->assertOk()->assertJsonPath('data.permissions.manage', false);
    // Acuerdo con el frontend: la vista previa no muta nada y basta `.read`.
    $this->actingAs($reader)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => 'T', 'body' => 'B'])->assertOk();
    nt23Put($reader, 'certificate.available', ['expected_version' => 1, 'title' => 'x'])->assertNotFound();
    $this->actingAs($reader)->postJson(NT23_BASE.'/certificate.available/test')->assertNotFound();
});

test('spec 023 FR-005 FR-013 FR-014: editar el texto crea una versión, sube la versión vigente y audita sin el texto', function () {
    nt23Put($this->staff, 'service_request.submitted', [
        'expected_version' => 1,
        'title' => 'Nueva solicitud {request_code}',
        'body' => '{generator} envió la solicitud {request_code}.',
    ])->assertOk()
        ->assertJsonPath('data.template.version', 2)
        ->assertJsonPath('data.template.title', 'Nueva solicitud {request_code}');

    $template = nt23Event('service_request.submitted')->template;
    $version = $template->versions()->where('version', 2)->sole();
    expect($template->updated_by)->toBe($this->staff->id)
        ->and($version->reason)->toBe('EDIT')
        ->and($version->title)->toBe('Nueva solicitud {request_code}')
        ->and($version->created_by)->toBe($this->staff->id)
        ->and($version->is_active)->toBeTrue()
        ->and($version->criticality)->toBe('NORMAL');

    $log = SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_UPDATED')->sole();
    expect($log->user_id)->toBe($this->staff->id)
        ->and($log->metadata['event_code'])->toBe('service_request.submitted')
        ->and($log->metadata['version'])->toBe(2)
        ->and($log->metadata['changed'])->toEqualCanonicalizing(['title', 'body'])
        ->and(json_encode($log->metadata))->not->toContain('Nueva solicitud');
});

test('spec 023 FR-015: un guardado con una versión vieja recibe 409 TEMPLATE_CHANGED', function () {
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => 'Primero'])->assertOk();

    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => 'Segundo'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'TEMPLATE_CHANGED');

    expect(nt23Event('service_request.submitted')->template->title)->toBe('Primero');
});

test('spec 023 FR-006: una variable que el aviso no ofrece no se guarda y se indica cuál', function () {
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => 'Hola {persona}', 'body' => 'Sede {sede} de {generator}'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'UNKNOWN_VARIABLE')
        ->assertJsonPath('variables', ['persona', 'sede'])
        ->assertJsonPath('malformed', false);

    // Acuerdo con el frontend: las llaves sueltas o vacías van en `malformed`, no en `variables`.
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'body' => 'Llave {suelta y {} y {Generator} y {persona}'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'UNKNOWN_VARIABLE')
        ->assertJsonPath('variables', ['persona'])
        ->assertJsonPath('malformed', true);

    expect(nt23Event('service_request.submitted')->template->version)->toBe(1);
});

test('spec 023 FR-005: título o cuerpo vacíos o demasiado largos se rechazan', function (array $payload, string $field) {
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, ...$payload])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'título vacío' => [['title' => ''], 'title'],
    'cuerpo en blanco' => [['body' => '   '], 'body'],
    'título largo' => [['title' => str_repeat('a', 201)], 'title'],
    'cuerpo largo' => [['body' => str_repeat('a', 501)], 'body'],
    'caracteres de control' => [['title' => "Hola\x07"], 'title'],
    'sin versión' => [['expected_version' => null, 'title' => 'x'], 'expected_version'],
    'criticidad desconocida' => [['criticality' => 'HIGH'], 'criticality'],
]);

test('spec 023 FR-003: un aviso crítico no se puede desactivar', function () {
    nt23Put($this->staff, 'certificate.available', ['expected_version' => 1, 'is_active' => false])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CRITICAL_CANNOT_BE_DISABLED');

    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'is_active' => false])->assertOk();
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 2, 'criticality' => 'CRITICAL'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CRITICAL_CANNOT_BE_DISABLED');

    expect(nt23Event('certificate.available')->is_active)->toBeTrue();
});

test('spec 023 FR-003: quitar la marca de crítico y desactivar en el mismo guardado se permite y queda en la versión', function () {
    nt23Put($this->staff, 'certificate.available', ['expected_version' => 1, 'criticality' => 'NORMAL', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.criticality', 'NORMAL');

    $version = nt23Event('certificate.available')->template->versions()->where('version', 2)->sole();
    expect($version->is_active)->toBeFalse()
        ->and($version->criticality)->toBe('NORMAL');
    expect(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_UPDATED')->sole()->metadata['changed'])->toEqualCanonicalizing(['is_active', 'criticality']);
});

test('spec 023 FR-002 Clarification 15: un aviso inactivo no crea notificaciones en la bandeja, pero el correo sale', function () {
    Notification::fake();
    nt23Put($this->staff, 'certificate.available', ['expected_version' => 1, 'criticality' => 'NORMAL', 'is_active' => false])->assertOk();
    $organization = Organization::factory()->create();
    $user = inboxUserWithPermission($organization, 'certificates.read');

    OrganizationNotifier::notify($organization->id, 'certificates.read', new CertificateAvailableNotification([
        'uuid' => '9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60', 'certificate_code' => 'CER-1', 'service_request_code' => null,
        'generator' => null, 'branch' => null, 'gestor' => 'G', 'issued_at' => null, 'version_number' => 1,
    ]));

    expect(InboxNotification::query()->count())->toBe(0);
    Notification::assertSentTo($user, CertificateAvailableNotification::class);
});

test('spec 023 FR-013: un guardado sin cambios no crea versión ni auditoría', function () {
    $event = nt23Event('service_request.submitted');

    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => $event->default_title, 'is_active' => true])
        ->assertOk()
        ->assertJsonPath('data.template.version', 1);

    expect($event->template->versions()->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_UPDATED')->exists())->toBeFalse();
});

test('spec 023 FR-007: la vista previa arma el texto con los datos de ejemplo', function () {
    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/preview', [
        'title' => 'Certificado {certificate_code}',
        'body' => 'De {gestor}.',
    ])->assertOk()->assertExactJson(['data' => [
        'title' => 'Certificado CER-2026-000001',
        'body' => 'De Gestión Ambiental S.A.S..',
        'length' => ['title' => 27, 'body' => 28],
        'near_limit' => false,
    ]]);

    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => '{persona}', 'body' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'UNKNOWN_VARIABLE')
        ->assertJsonPath('variables', ['persona']);

    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => '', 'body' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors(['title']);
});

test('spec 023 FR-007: la prueba crea una notificación solo en la bandeja del actor, marcada, sin enlace ni permiso, y se audita', function () {
    $other = nt23Staff();

    $uuid = $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test')
        ->assertCreated()
        ->json('data.uuid');

    $row = InboxNotification::query()->sole();
    expect($row->uuid)->toBe($uuid)
        ->and($row->user_id)->toBe($this->staff->id)
        ->and($row->tenant_organization_id)->toBe($this->staff->tenant_organization_id)
        ->and($row->is_test)->toBeTrue()
        ->and($row->href)->toBeNull()
        ->and($row->permission_code)->toBeNull()
        ->and($row->event_key)->toStartWith('test:certificate.available:')
        ->and($row->title)->toBe('Certificado disponible')
        ->and($row->body)->toBe('Ya puede consultar el certificado CER-2026-000001 de Gestión Ambiental S.A.S..')
        ->and(InboxNotification::query()->where('user_id', $other->id)->exists())->toBeFalse();

    expect(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_TEST_SENT')->sole()->metadata['event_code'])->toBe('certificate.available');

    $this->actingAs($this->staff)->getJson('/api/admin/me/notifications')->assertOk()
        ->assertJsonPath('data.0.is_test', true)
        ->assertJsonPath('data.0.href', null);
});

test('spec 023 FR-007: la prueba puede usar un texto aún sin guardar y valida sus variables', function () {
    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test', ['title' => 'Borrador {certificate_code}', 'body' => 'Sin guardar'])
        ->assertCreated();

    expect(InboxNotification::query()->sole()->title)->toBe('Borrador CER-2026-000001')
        ->and(nt23Event('certificate.available')->template->version)->toBe(1);

    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test', ['title' => '{persona}', 'body' => 'x'])
        ->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_VARIABLE');
});

test('spec 023 FR-007: la prueba tiene un limitador de 10 por minuto', function () {
    foreach (range(1, 10) as $ignored) {
        $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test')->assertCreated();
    }

    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test')->assertTooManyRequests();
    expect(InboxNotification::query()->count())->toBe(10);
});

test('spec 023 contracts §8: las notificaciones normales llevan is_test en false', function () {
    $user = inboxUserWithPermission(Organization::factory()->create(), 'certificates.read');
    InboxNotification::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->getJson('/api/admin/me/notifications')->assertOk()->assertJsonPath('data.0.is_test', false);
});

test('spec 023 FR-008: con un texto vigente que ya no es válido se puede cambiar la activación; el detalle lo marca', function () {
    nt23Event('service_request.submitted')->template->forceFill(['title' => 'Hola {placa}'])->save();

    $this->actingAs($this->staff)->getJson(NT23_BASE.'/service_request.submitted')->assertOk()
        ->assertJsonPath('data.template.invalid_variables', ['placa']);

    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'is_active' => false])->assertOk();
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 2, 'title' => 'Otra {placa}'])
        ->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_VARIABLE');
});

test('spec 023 B4: la vista previa indica el largo armado y si queda a menos del 20 % del límite, sin recortar', function () {
    // gestor = "Gestión Ambiental S.A.S." (24); 17 repeticiones + espacios superan 400 caracteres del cuerpo.
    $body = trim(str_repeat('{gestor} ', 17));
    $response = $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => 'T', 'body' => $body])->assertOk();

    expect($response->json('data.length.body'))->toBe(mb_strlen($response->json('data.body')))
        ->and($response->json('data.length.body'))->toBe(17 * 24 + 16)
        ->and($response->json('data.near_limit'))->toBeTrue();

    $over = trim(str_repeat('{gestor} ', 25));
    $response = $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/preview', ['title' => 'T', 'body' => $over])->assertOk();
    expect($response->json('data.length.body'))->toBe(25 * 24 + 24)
        ->and(mb_strlen($response->json('data.body')))->toBe(25 * 24 + 24)
        ->and($response->json('data.body'))->not->toContain('…')
        ->and($response->json('data.near_limit'))->toBeTrue();
});

test('spec 023 B4: la prueba no recorta: si el texto armado pasa el límite se rechaza', function () {
    $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test', ['title' => 'T', 'body' => trim(str_repeat('{gestor} ', 25))])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'RENDERED_TOO_LONG')
        ->assertJsonValidationErrors(['body']);

    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 023 M2: título y cuerpo con direcciones web, correos o dominios se rechazan en PUT, vista previa y prueba', function (string $text) {
    $message = 'No se permiten direcciones web, correos ni dominios en el texto.';

    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => "Ver {$text}"])
        ->assertUnprocessable()->assertJsonPath('errors.title.0', $message);
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'body' => "Ver {$text}"])
        ->assertUnprocessable()->assertJsonPath('errors.body.0', $message);
    $this->actingAs($this->staff)->postJson(NT23_BASE.'/service_request.submitted/preview', ['title' => 'T', 'body' => "Ver {$text}"])
        ->assertUnprocessable()->assertJsonPath('errors.body.0', $message);
    $this->actingAs($this->staff)->postJson(NT23_BASE.'/service_request.submitted/test', ['title' => "Ver {$text}"])
        ->assertUnprocessable()->assertJsonPath('errors.title.0', $message);
})->with(['https://malo.test', 'www.malo', 'soporte@malo.co', 'malo.co']);

test('spec 023 M2: los códigos de negocio y abreviaturas se aceptan', function () {
    nt23Put($this->staff, 'service_request.submitted', [
        'expected_version' => 1,
        'title' => 'Solicitud {request_code} (SR-23-ITIEVR9E)',
        'body' => '{generator} S.A.S. envió 1.250 kg de Aceite usado (RES-0001), certificado CER-2026-000001.',
    ])->assertOk();
});

test('spec 023 B1: un cuerpo con UTF-8 inválido responde 422, no 500', function () {
    $this->actingAs($this->staff)->put(NT23_BASE.'/service_request.submitted', ['expected_version' => 1, 'body' => "Hola \xC3\x28"], ['Accept' => 'application/json'])
        ->assertUnprocessable();
    $this->actingAs($this->staff)->post(NT23_BASE.'/service_request.submitted/preview', ['title' => 'T', 'body' => "Hola \xC3\x28"], ['Accept' => 'application/json'])
        ->assertUnprocessable();

    expect(nt23Event('service_request.submitted')->template->version)->toBe(1);
});

test('spec 023 B2: caracteres de dirección (bidi) se rechazan', function () {
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'title' => "Hola \u{202E}odarbo"])
        ->assertUnprocessable()->assertJsonValidationErrors(['title']);
});

test('spec 023 I2: el detalle expone todos los permisos con que sale el aviso', function () {
    $this->actingAs($this->staff)->getJson(NT23_BASE.'/relationship.created')->assertOk()
        ->assertJsonPath('data.permission_code', 'generator_gestor_relationships.read')
        ->assertJsonPath('data.permission_codes', ['generator_gestor_relationships.read', 'generator_subgestor_relationships.read']);
    $this->actingAs($this->staff)->getJson(NT23_BASE.'/certificate.available')->assertOk()
        ->assertJsonPath('data.permission_codes', ['certificates.read']);
    $this->actingAs($this->staff)->getJson(NT23_BASE.'/crew.assigned')->assertOk()
        ->assertJsonPath('data.permission_codes', []);
});

test('spec 023 FR-007 (revisión de código 3): un actor sin acceso recibe 404 también después de 10 llamadas a la prueba', function () {
    $clientAdmin = nt23ClientAdmin();

    foreach (range(1, 12) as $ignored) {
        $this->actingAs($clientAdmin)->postJson(NT23_BASE.'/certificate.available/test')->assertNotFound();
    }
});

test('spec 023 FR-007 (revisión de código 3): el límite de la prueba responde 429 con Retry-After', function () {
    foreach (range(1, 10) as $ignored) {
        $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test')->assertCreated();
    }

    $response = $this->actingAs($this->staff)->postJson(NT23_BASE.'/certificate.available/test')->assertTooManyRequests();
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('spec 023 FR-013 (revisión de código 4): is_active como 1 o "1" sin cambio real no crea versión', function (mixed $value) {
    nt23Put($this->staff, 'service_request.submitted', ['expected_version' => 1, 'is_active' => $value])
        ->assertOk()->assertJsonPath('data.template.version', 1);

    expect(nt23Event('service_request.submitted')->template->versions()->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'NOTIFICATION_TEMPLATE_UPDATED')->exists())->toBeFalse();
})->with([1, '1', true]);
