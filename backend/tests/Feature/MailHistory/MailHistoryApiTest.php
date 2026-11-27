<?php

use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Policies\MailHistoryPolicy;

// Spec 024 (T009; contracts §1–§3; FR-007, FR-008, FR-013; CU-058.1–.6,
// RN-NOT-131): lista, detalle y HTML del historial de correos, solo para el
// staff ADMINISTRADOR de EcoLink.

const MH24_API = '/api/admin/mail-history';

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
});

test('spec 024 FR-007: lista del más reciente al más antiguo, paginada de a 25, con los campos del contrato', function () {
    $organization = Organization::factory()->create(['legal_name' => 'Acme SAS']);
    $person = Person::factory()->create(['first_name' => 'Laura', 'last_name' => 'Gómez']);
    $user = User::factory()->create(['person_id' => $person->id]);

    MailNotification::factory()->count(26)->sequence(fn ($sequence) => ['created_at' => now()->subMinutes(30 - $sequence->index)])->create();
    $newest = MailNotification::factory()->create(['created_at' => now(), 'recipient_user_id' => $user->id, 'organization_id' => $organization->id, 'mail_type' => 'conciliation.agreed']);

    $response = $this->actingAs($this->staff)->getJson(MH24_API)->assertOk();
    $first = $response->json('data.0');

    expect($response->json('data'))->toHaveCount(25)
        ->and($response->json('meta.total'))->toBe(27)
        ->and($response->json('meta.last_page'))->toBe(2)
        ->and(array_keys($first))->toBe(['uuid', 'created_at', 'status', 'category', 'mail_type', 'mail_type_label', 'recipient_email', 'recipient_user', 'organization', 'subject', 'attempts', 'is_resend'])
        ->and($first['uuid'])->toBe($newest->uuid)
        ->and($first['mail_type_label'])->toBe('Conciliación de peso acordada')
        ->and($first['recipient_user'])->toBe(['name' => 'Laura Gómez'])
        ->and($first['organization'])->toBe(['id' => $organization->id, 'name' => 'Acme SAS'])
        ->and($first['is_resend'])->toBeFalse()
        ->and(collect($response->json('data'))->pluck('created_at')->all())->toBe(collect($response->json('data'))->pluck('created_at')->sortDesc()->values()->all());

    expect($response->json('meta'))->toHaveKeys(['current_page', 'last_page', 'per_page', 'total', 'mail_types', 'organizations', 'permissions'])
        ->and($response->json('meta.current_page'))->toBe(1)
        ->and($response->json('meta.per_page'))->toBe(25)
        ->and($response->json('meta.organizations'))->toBe([['id' => $organization->id, 'name' => 'Acme SAS']])
        ->and($response->json('meta.permissions'))->toBe(['resend' => true, 'export' => true]);

    $types = collect($response->json('meta.mail_types'));
    expect($types->firstWhere('key', 'conciliation.agreed'))->toBe(['key' => 'conciliation.agreed', 'label' => 'Conciliación de peso acordada', 'category' => 'BUSINESS'])
        ->and($types->firstWhere('key', 'account.password_recovery_code')['category'])->toBe('ACCOUNT');
});

test('spec 024 FR-007: filtra por estado, categoría, tipo, organización, destinatario, fechas y asunto', function () {
    $organization = Organization::factory()->create();
    $person = Person::factory()->create(['first_name' => 'Marta', 'last_name' => 'Quintero']);
    $user = User::factory()->create(['person_id' => $person->id]);

    $failed = MailNotification::factory()->failed()->create(['subject' => 'Recolección programada — SOL-1']);
    $account = MailNotification::factory()->account()->create();
    $typed = MailNotification::factory()->create(['mail_type' => 'certificate.available']);
    $ofOrganization = MailNotification::factory()->create(['organization_id' => $organization->id]);
    $byEmail = MailNotification::factory()->create(['recipient_email' => 'buscada@cliente.test']);
    $byName = MailNotification::factory()->create(['recipient_user_id' => $user->id]);
    $old = MailNotification::factory()->create(['created_at' => now()->subDays(40)]);

    $uuids = fn (string $query) => collect($this->actingAs($this->staff)->getJson(MH24_API.'?'.$query)->assertOk()->json('data'))->pluck('uuid')->all();

    expect($uuids('status=FAILED'))->toBe([$failed->uuid])
        ->and($uuids('category=ACCOUNT'))->toBe([$account->uuid])
        ->and($uuids('mail_type=certificate.available'))->toBe([$typed->uuid])
        ->and($uuids('organization_id='.$organization->id))->toBe([$ofOrganization->uuid])
        ->and($uuids('recipient=BUSCADA@cliente'))->toBe([$byEmail->uuid])
        ->and($uuids('recipient=quintero'))->toBe([$byName->uuid])
        ->and($uuids('q=sol-1'))->toBe([$failed->uuid])
        ->and($uuids('to='.now()->subDays(30)->toDateString()))->toBe([$old->uuid])
        ->and($uuids('from='.now()->subDays(41)->toDateString().'&to='.now()->subDays(39)->toDateString()))->toBe([$old->uuid])
        ->and($uuids('from='.now()->toDateString()))->not->toContain($old->uuid);

    $this->actingAs($this->staff)->getJson(MH24_API.'?status=OPENED')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->actingAs($this->staff)->getJson(MH24_API.'?from=2026-12-01&to=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors(['to']);
});

test('spec 024 FR-008: el detalle trae cuerpo, adjuntos, línea de tiempo, original y reenvíos', function () {
    $original = MailNotification::factory()->failed()->create([
        'attachments' => [['name' => 'MAN-2026-000001.pdf', 'mime' => 'application/pdf', 'size' => 1234, 'sha256' => str_repeat('a', 64), 'file_id' => null]],
    ]);
    MailNotificationDelivery::query()->create(['notification_id' => $original->id, 'event_type' => 'ATTEMPT', 'attempt' => 1, 'occurred_at' => now()->subMinutes(5)]);
    MailNotificationDelivery::query()->create(['notification_id' => $original->id, 'event_type' => 'FAILED', 'attempt' => 1, 'occurred_at' => now()->subMinutes(4), 'error_message' => 'Connection refused']);
    $resend = MailNotification::factory()->create(['parent_notification_id' => $original->id, 'triggered_by_user_id' => $this->staff->id]);

    $data = $this->actingAs($this->staff)->getJson(MH24_API.'/'.$original->uuid)->assertOk()->json('data');

    expect($data['uuid'])->toBe($original->uuid)
        ->and($data['text_body'])->toBe($original->text_body)
        ->and($data['html_available'])->toBeTrue()
        ->and($data['attachments'][0])->toBe(['name' => 'MAN-2026-000001.pdf', 'mime' => 'application/pdf', 'size' => 1234, 'sha256' => str_repeat('a', 64)])
        ->and(collect($data['deliveries'])->pluck('event_type')->all())->toBe(['ATTEMPT', 'FAILED'])
        ->and(array_keys($data['deliveries'][0]))->toBe(['event_type', 'attempt', 'occurred_at', 'external_message_id', 'error_message', 'unconfirmed'])
        ->and(collect($data['deliveries'])->pluck('unconfirmed')->all())->toBe([false, false])
        ->and($data['deliveries'][1]['error_message'])->toBe('Connection refused')
        ->and($data['parent'])->toBeNull()
        ->and($data['resends'])->toBe([['uuid' => $resend->uuid, 'created_at' => $resend->created_at->toIso8601String(), 'status' => 'QUEUED']])
        ->and($data['last_error'])->toBe($original->last_error)
        ->and($data['permissions'])->toBe(['resend' => true, 'export' => true])
        ->and($data)->toHaveKeys(['can_resend', 'resend_blocked_reason']);

    $child = $this->actingAs($this->staff)->getJson(MH24_API.'/'.$resend->uuid)->assertOk()->json('data');
    expect($child['parent'])->toBe(['uuid' => $original->uuid, 'created_at' => $original->created_at->toIso8601String()])
        ->and($child['is_resend'])->toBeTrue();
});

test('spec 024 FR-008: un correo de cuenta no tiene HTML ni reenvío', function () {
    $account = MailNotification::factory()->account()->create();

    $data = $this->actingAs($this->staff)->getJson(MH24_API.'/'.$account->uuid)->assertOk()->json('data');

    expect($data['html_available'])->toBeFalse()
        ->and($data['can_resend'])->toBeFalse()
        ->and($data['resend_blocked_reason'])->toBe('NOT_RESENDABLE');

    $this->actingAs($this->staff)->get(MH24_API.'/'.$account->uuid.'/html')->assertNotFound();
    $this->actingAs($this->staff)->getJson(MH24_API.'/'.$account->uuid.'/html')->assertNotFound()->assertJsonPath('message', 'No se encontró el correo.');
});

test('spec 024 FR-012/FR-013: meta.permissions refleja los permisos del actor', function () {
    $staff = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', MailHistoryPolicy::READ_PERMISSION)->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $staff->id, 'role_id' => $role->id, 'is_active' => true]);
    $mail = MailNotification::factory()->create();

    expect($this->actingAs($staff)->getJson(MH24_API)->assertOk()->json('meta.permissions'))->toBe(['resend' => false, 'export' => false])
        ->and($this->actingAs($staff)->getJson(MH24_API.'/'.$mail->uuid)->assertOk()->json('data.permissions'))->toBe(['resend' => false, 'export' => false]);
});

test('spec 024 FR-008: el HTML guardado se sirve con CSP restrictiva para el iframe sandbox', function () {
    $mail = MailNotification::factory()->create(['html_body' => '<html><body><p>Hola</p><script>alert(1)</script></body></html>']);

    $response = $this->actingAs($this->staff)->get(MH24_API.'/'.$mail->uuid.'/html')->assertOk();

    expect($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'; sandbox")
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and($response->getContent())->toBe($mail->html_body);
});

test('spec 024 FR-013: cualquier otro actor recibe el mismo 404 que un correo inexistente', function () {
    $mail = MailNotification::factory()->create();
    $missing = $this->actingAs($this->staff)->getJson(MH24_API.'/00000000-0000-0000-0000-000000000000')->assertNotFound()->json('message');

    foreach ([nt23ClientAdmin(), nt23Staff(['LOGÍSTICA', 'OPERACIONES'])] as $actor) {
        $this->actingAs($actor)->getJson(MH24_API)->assertNotFound();
        $this->actingAs($actor)->getJson(MH24_API.'?status=OTRO')->assertNotFound();
        expect($this->actingAs($actor)->getJson(MH24_API.'/'.$mail->uuid)->assertNotFound()->json('message'))->toBe($missing);
        $this->actingAs($actor)->get(MH24_API.'/'.$mail->uuid.'/html')->assertNotFound();
        $this->actingAs($actor)->getJson(MH24_API.'/'.$mail->uuid.'/html')->assertNotFound()->assertJsonPath('message', $missing);
    }

    $this->app['auth']->forgetGuards();
    $this->getJson(MH24_API)->assertUnauthorized();
});

test('spec 024 M3: consultar el detalle y el HTML queda auditado sin contenido', function () {
    $mail = MailNotification::factory()->create(['subject' => 'Asunto privado']);

    $this->actingAs($this->staff)->getJson(MH24_API.'/'.$mail->uuid)->assertOk();
    $this->actingAs($this->staff)->get(MH24_API.'/'.$mail->uuid.'/html')->assertOk();

    $logs = SecurityLog::query()->where('event_type', 'MAIL_HISTORY_VIEWED')->orderBy('id')->get();

    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('user_id')->unique()->all())->toBe([$this->staff->id])
        ->and($logs->pluck('metadata')->all())->toEqual([['mail_uuid' => $mail->uuid, 'view' => 'detail'], ['mail_uuid' => $mail->uuid, 'view' => 'html']])
        ->and($logs->pluck('description')->implode(' '))->not->toContain('Asunto privado');

    $this->actingAs(nt23ClientAdmin())->getJson(MH24_API.'/'.$mail->uuid)->assertNotFound();
    expect(SecurityLog::query()->where('event_type', 'MAIL_HISTORY_VIEWED')->count())->toBe(2);
});

test('spec 024 M1: el detalle expone la dirección efectiva del reenvío', function () {
    $mail = MailNotification::factory()->create(['recipient_email' => 'externo@transportes.test']);

    $data = $this->actingAs($this->staff)->getJson(MH24_API.'/'.$mail->uuid)->assertOk()->json('data');

    expect($data['resend_address'])->toBe('externo@transportes.test')
        ->and($data)->toHaveKey('resend_blocked_message');
});

test('spec 024 FR-002: un fallo puesto por el cierre de intentos se marca como sin confirmación', function () {
    $mail = MailNotification::factory()->attempting()->create();
    $mail->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();
    $this->artisan('notifications:close-stale-mail')->assertSuccessful();

    $deliveries = $this->actingAs($this->staff)->getJson(MH24_API.'/'.$mail->uuid)->assertOk()->json('data.deliveries');
    $failed = collect($deliveries)->firstWhere('event_type', 'FAILED');

    expect($failed['unconfirmed'])->toBeTrue()
        ->and($failed['error_message'])->toBe('Sin confirmación del servidor de correo');
});
