<?php

use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Notifications\InvitationRevokedNotification;
use App\Notifications\UserInvitationNotification;
use App\Services\GeneratorBulkImportService;
use App\Services\TransportPersonnelUserLink;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Spec 001 (T019, FR-023, aclaración 4, research R10.3): corrección del correo
// de un administrador todavía pendiente creado por una carga masiva, con
// reenvío de la invitación a 30 días. Contrato
// `PUT /api/admin/generators/bulk-imports/{uuid}/items/{row}/invited-email`.
// Prefijo `gbie`.

beforeEach(function () {
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    Notification::fake();
});

function gbieUser(array $codes, ?int $tenantId): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantId, 'organization_id' => $tenantId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

/**
 * Carga de un Subgestor con un Generador creado en la fila 2, cuyo
 * administrador sigue pendiente y tiene una invitación vigente.
 *
 * @return array{import: GeneratorBulkImport, item: GeneratorBulkImportItem, admin: User, token: string, acting: Organization}
 */
function gbieScenario(string $adminStatus = 'PENDING_ACTIVATION'): array
{
    $acting = Organization::factory()->create(['legal_name' => 'Subgestor Uno S.A.S.']);
    $generator = Organization::factory()->create(['legal_name' => 'Generador Nuevo S.A.S.', 'tax_id' => '900111222', 'tax_id_type' => 'NIT']);
    $person = Person::factory()->create(['email' => 'equivocado@generador.example.com']);
    $admin = User::factory()->create([
        'tenant_organization_id' => $generator->id,
        'organization_id' => $generator->id,
        'person_id' => $person->id,
        'username' => 'generador.nuevo',
        'email' => 'equivocado@generador.example.com',
        'user_status_id' => UserStatus::query()->where('code', $adminStatus)->value('id'),
    ]);
    $token = UserInvitation::issueFor($admin, null, 30);

    $import = GeneratorBulkImport::factory()->completed()->create(['acting_organization_id' => $acting->id]);
    $item = GeneratorBulkImportItem::factory()->created()->create([
        'generator_bulk_import_id' => $import->id,
        'first_row' => 2,
        'tax_id' => '900111222',
        'legal_name' => 'Generador Nuevo S.A.S.',
        'organization_id' => $generator->id,
        'invited_user_id' => $admin->id,
        'invited_username' => 'generador.nuevo',
        'invited_email' => 'equivocado@generador.example.com',
    ]);

    return ['import' => $import, 'item' => $item, 'admin' => $admin, 'token' => $token, 'acting' => $acting];
}

function gbieUrl(GeneratorBulkImport|string $import, int $row = 2): string
{
    $uuid = $import instanceof GeneratorBulkImport ? $import->uuid : $import;

    return "/api/admin/generators/bulk-imports/{$uuid}/items/{$row}/invited-email";
}

function gbieStaff(): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return gbieUser([], $platform->id);
}

test('spec 001 FR-023 staff de EcoLink corrige el correo (200) y la respuesta lo enmascara', function () {
    $scenario = gbieScenario();

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])
        ->assertOk()
        ->assertJsonPath('data.row', 2)
        ->assertJsonPath('data.outcome', 'CREATED')
        ->assertJsonPath('data.invited_username', 'generador.nuevo')
        ->assertJsonPath('data.invited_email', TransportPersonnelUserLink::maskEmail('correcto@generador.example.com'))
        ->assertJsonPath('data.invitation_status', 'PENDING')
        ->assertJsonPath('data.can_correct_email', true)
        ->assertDontSee('correcto@generador.example.com');
});

test('spec 001 FR-023 un usuario de la organización actora con permiso de gestión de usuarios corrige el correo (200)', function () {
    $scenario = gbieScenario();
    $actor = gbieUser(['users.update'], $scenario['acting']->id);

    $this->actingAs($actor)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertOk();
});

// Aclaración 6 (2026-11-20): sin `users.update` la carga no es visible para
// la organización actora (salvo para quien la subió), así que es 404 como el
// show; antes era 403.
test('spec 001 FR-023 aclaración 6 un usuario de la organización actora sin permiso de gestión de usuarios recibe 404', function () {
    $scenario = gbieScenario();
    $actor = gbieUser(['users.read'], $scenario['acting']->id);

    $this->actingAs($actor)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])
        ->assertNotFound()
        ->assertJsonPath('message', GeneratorBulkImport::NOT_FOUND_MESSAGE);

    expect($scenario['admin']->fresh()->email)->toBe('equivocado@generador.example.com');
});

test('spec 001 FR-023 aclaración 6 quien subió la carga sin permiso de gestión de usuarios la ve pero recibe 403 al corregir', function () {
    $scenario = gbieScenario();
    $owner = $scenario['import']->creator;

    $this->actingAs($owner)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertForbidden();

    expect($scenario['admin']->fresh()->email)->toBe('equivocado@generador.example.com');
});

test('spec 001 FR-008 FR-023 un usuario de otra organización recibe 404 con el mismo cuerpo que una carga inexistente', function () {
    $scenario = gbieScenario();
    $outsider = gbieUser(['users.update'], Organization::factory()->create()->id);

    $hidden = $this->actingAs($outsider)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertNotFound();
    $missing = $this->actingAs($outsider)->putJson(gbieUrl((string) Str::uuid()), ['email' => 'correcto@generador.example.com'])->assertNotFound();
    $malformed = $this->actingAs($outsider)->putJson(gbieUrl('no-es-un-uuid'), ['email' => 'correcto@generador.example.com'])->assertNotFound();

    expect($hidden->json('message'))->toBe($missing->json('message'))
        ->and($malformed->json('message'))->toBe($missing->json('message'))
        ->and(array_keys($hidden->json()))->toBe(array_keys($missing->json()))
        ->and($scenario['admin']->fresh()->email)->toBe('equivocado@generador.example.com');
});

test('spec 001 FR-023 una fila que no es un Generador creado de esa carga recibe 404', function () {
    $scenario = gbieScenario();
    GeneratorBulkImportItem::factory()->linkedExisting()->create(['generator_bulk_import_id' => $scenario['import']->id, 'first_row' => 5]);

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import'], 5), ['email' => 'correcto@generador.example.com'])->assertNotFound();
    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import'], 9), ['email' => 'correcto@generador.example.com'])->assertNotFound();
});

test('spec 001 FR-023 FR-025 si el administrador ya activó su cuenta responde 422 y no cambia nada', function () {
    $scenario = gbieScenario('ACTIVE');

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Este administrador ya activó su cuenta; ya no se puede corregir el correo.');

    expect($scenario['admin']->fresh()->email)->toBe('equivocado@generador.example.com');
});

test('spec 001 FR-013 FR-014 un correo en uso por un usuario o una persona responde 422 con el mensaje único', function (string $source) {
    $scenario = gbieScenario();
    $source === 'users'
        ? User::factory()->create(['email' => 'usado@otra.example.com'])
        : Person::factory()->create(['email' => 'usado@otra.example.com']);

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => '  USADO@otra.example.com '])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', GeneratorBulkImportService::ROW_REJECTED_MESSAGE)
        ->assertJsonPath('errors.email.0', 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.');

    expect($scenario['admin']->fresh()->email)->toBe('equivocado@generador.example.com');
})->with(['users', 'people']);

test('spec 001 FR-023 un correo con formato inválido responde 422', function () {
    $scenario = gbieScenario();

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => 'no-es-correo'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

test('spec 001 FR-023 tras corregir, el correo cambia en users, people y el ítem, y el token viejo deja de servir', function () {
    $scenario = gbieScenario();
    $this->freezeTime();

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => ' Correcto@Generador.Example.com '])->assertOk();

    $admin = $scenario['admin']->fresh();
    expect($admin->email)->toBe('correcto@generador.example.com')
        ->and($admin->person->fresh()->email)->toBe('correcto@generador.example.com')
        ->and($scenario['item']->fresh()->invited_email)->toBe('correcto@generador.example.com')
        ->and(UserInvitation::findValidByPlainToken($scenario['token']))->toBeNull();

    $invitation = DB::table('user_invitations')->where('user_id', $admin->id)->first();
    expect(now()->parse($invitation->expires_at)->timestamp)->toBe(now()->addDays(30)->timestamp);

    Notification::assertSentToTimes($admin, UserInvitationNotification::class, 2);
    Notification::assertSentTo($admin, UserInvitationNotification::class, fn (UserInvitationNotification $notification) => str_contains(
        (string) $notification->toMail($admin)->render(),
        'administrador de Generador Nuevo S.A.S. (NIT 900111222), registrada en EcoLink por Subgestor Uno S.A.S.',
    ));
});

test('spec 001 FR-023 se registra USER_INVITATION_EMAIL_CORRECTED con los dos correos enmascarados', function () {
    $scenario = gbieScenario();
    $staff = gbieStaff();

    $this->actingAs($staff)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertOk();

    $log = SecurityLog::query()->where('event_type', 'USER_INVITATION_EMAIL_CORRECTED')->firstOrFail();
    expect($log->user_id)->toBe($staff->id)
        ->and($log->metadata['user_id'])->toBe($scenario['admin']->id)
        ->and($log->metadata['previous_email'])->toBe(TransportPersonnelUserLink::maskEmail('equivocado@generador.example.com'))
        ->and($log->metadata['new_email'])->toBe(TransportPersonnelUserLink::maskEmail('correcto@generador.example.com'))
        ->and(json_encode($log->metadata).$log->description)->not->toContain('equivocado@generador.example.com')
        ->not->toContain('correcto@generador.example.com');
});

test('spec 001 FR-023 el endpoint tiene su propio límite de 20 por hora y responde 429', function () {
    $scenario = gbieScenario();
    $staff = gbieStaff();

    foreach (range(1, 20) as $attempt) {
        $this->actingAs($staff)->putJson(gbieUrl($scenario['import']), ['email' => "correcto{$attempt}@generador.example.com"])->assertOk();
    }

    $this->actingAs($staff)->putJson(gbieUrl($scenario['import']), ['email' => 'otro@generador.example.com'])->assertStatus(429);
});

// ---- Revisión de seguridad de la spec 001 (T041): H4 y aviso de anulación ----

test('spec 001 FR-023 H4 el límite también es de 20 por hora por organización, sumando a todos sus usuarios', function (bool $staff) {
    $scenario = gbieScenario();
    [$first, $second] = $staff
        ? [gbieStaff(), gbieStaff()]
        : [gbieUser(['users.update'], $scenario['acting']->id), gbieUser(['users.update'], $scenario['acting']->id)];

    foreach (range(1, 15) as $attempt) {
        $this->actingAs($first)->putJson(gbieUrl($scenario['import']), ['email' => "uno{$attempt}@generador.example.com"])->assertOk();
    }

    foreach (range(1, 5) as $attempt) {
        $this->actingAs($second)->putJson(gbieUrl($scenario['import']), ['email' => "dos{$attempt}@generador.example.com"])->assertOk();
    }

    // El segundo usuario lleva 5 (lejos de su tope), pero la organización ya suma 20.
    $this->actingAs($second)->putJson(gbieUrl($scenario['import']), ['email' => 'tres@generador.example.com'])->assertStatus(429);
})->with(['organización actora' => false, 'staff de EcoLink' => true]);

test('spec 001 FR-023 H4 una corrección rechazada se audita como USER_INVITATION_EMAIL_CORRECTION_REJECTED con el correo enmascarado', function (string $case) {
    $scenario = gbieScenario($case === 'ya activo' ? 'ACTIVE' : 'PENDING_ACTIVATION');
    if ($case === 'correo en uso') {
        User::factory()->create(['email' => 'usado@otra.example.com']);
    }
    $staff = gbieStaff();

    $this->actingAs($staff)->putJson(gbieUrl($scenario['import']), ['email' => 'usado@otra.example.com'])->assertUnprocessable();

    $log = SecurityLog::query()->where('event_type', 'USER_INVITATION_EMAIL_CORRECTION_REJECTED')->firstOrFail();
    expect($log->result)->toBe('FAILURE')
        ->and($log->user_id)->toBe($staff->id)
        ->and($log->metadata['bulk_import_id'])->toBe($scenario['import']->uuid)
        ->and($log->metadata['row'])->toBe(2)
        ->and($log->metadata['attempted_email'])->toBe(TransportPersonnelUserLink::maskEmail('usado@otra.example.com'))
        ->and(json_encode($log->metadata).$log->description)->not->toContain('usado@otra.example.com')
        ->and(SecurityLog::query()->where('event_type', 'USER_INVITATION_EMAIL_CORRECTED')->exists())->toBeFalse();
})->with(['correo en uso', 'ya activo']);

test('spec 001 FR-023 al corregir, el correo anterior recibe el aviso de anulación y el nuevo no', function () {
    $scenario = gbieScenario();

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertOk();

    Notification::assertSentOnDemandTimes(InvitationRevokedNotification::class, 1);
    Notification::assertSentOnDemand(InvitationRevokedNotification::class, fn ($notification, array $channels, AnonymousNotifiable $notifiable) => $channels === ['mail']
        && $notifiable->routes === ['mail' => 'equivocado@generador.example.com']);
    Notification::assertNotSentTo($scenario['admin'], InvitationRevokedNotification::class);
});

test('spec 001 FR-023 el aviso de anulación no incluye el correo nuevo ni ningún enlace de activación', function () {
    $scenario = gbieScenario();

    $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertOk();

    Notification::assertSentOnDemand(InvitationRevokedNotification::class, function (InvitationRevokedNotification $notification, array $channels, AnonymousNotifiable $notifiable) {
        $mail = $notification->toMail($notifiable);
        $html = (string) $mail->render();
        $all = $html.json_encode($mail->toArray());

        $app = config('app.name');
        expect($mail->subject)->toBe("Tu invitación a {$app} fue anulada")
            ->and($mail->actionUrl)->toBeNull()
            ->and($html)->toContain("Tu invitación a {$app} como administrador de Generador Nuevo S.A.S. (NIT 900111222) fue anulada por Subgestor Uno S.A.S.. Si crees que es un error, avisa a soporte.")
            ->and($all)->not->toContain('correcto@generador.example.com')
            ->not->toContain('accept-invitation')
            ->not->toContain('token=');

        return true;
    });

    expect(new InvitationRevokedNotification('A', '1', 'B'))->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldQueue::class)
        ->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldBeEncrypted::class)
        ->and((new InvitationRevokedNotification('A', '1', 'B'))->afterCommit)->toBeTrue();
});

test('spec 001 FR-023 no se envía el aviso de anulación si el correo no cambió ni si la corrección se rechazó', function (string $case) {
    $scenario = gbieScenario($case === 'ya activo' ? 'ACTIVE' : 'PENDING_ACTIVATION');
    if ($case === 'correo en uso') {
        User::factory()->create(['email' => 'usado@otra.example.com']);
    }
    $email = $case === 'mismo correo' ? ' Equivocado@Generador.example.com ' : 'usado@otra.example.com';

    $response = $this->actingAs(gbieStaff())->putJson(gbieUrl($scenario['import']), ['email' => $email]);
    $case === 'mismo correo' ? $response->assertOk() : $response->assertUnprocessable();

    Notification::assertSentOnDemandTimes(InvitationRevokedNotification::class, 0);
})->with(['mismo correo', 'correo en uso', 'ya activo']);

test('spec 001 FR-023 en el aviso de anulación el texto del Excel sale escapado', function () {
    $notification = new InvitationRevokedNotification('<b>Gen</b> [clic](https://malo.example.com)', '900<i>1</i>', 'Sub & <script>x</script>');

    $html = (string) $notification->toMail(new AnonymousNotifiable)->render();

    expect($html)->toContain('&lt;b&gt;Gen&lt;/b&gt; [clic](https://malo.example.com)')
        ->toContain('900&lt;i&gt;1&lt;/i&gt;')
        ->toContain('Sub &amp; &lt;script&gt;x&lt;/script&gt;')
        ->not->toContain('<b>Gen</b>')
        ->not->toContain('<script>')
        ->not->toContain('href="https://malo.example.com"');
});

test('spec 001 FR-025 H3 la corrección bloquea al administrador antes de reemplazar su invitación (orden usuario → invitación)', function () {
    $scenario = gbieScenario();
    $staff = gbieStaff();
    $queries = new ArrayObject;
    DB::listen(fn (Illuminate\Database\Events\QueryExecuted $query) => $queries->append(strtolower($query->sql)));

    $this->actingAs($staff)->putJson(gbieUrl($scenario['import']), ['email' => 'correcto@generador.example.com'])->assertOk();

    $sqls = collect($queries->getArrayCopy());
    $userLock = $sqls->search(fn (string $sql) => str_contains($sql, 'from "users"') && str_contains($sql, 'for update'));
    $invitationDelete = $sqls->search(fn (string $sql) => str_starts_with($sql, 'delete from "user_invitations"'));

    expect($userLock)->not->toBeFalse()
        ->and($invitationDelete)->toBeGreaterThan($userLock);
});
