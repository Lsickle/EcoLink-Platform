<?php

use App\Models\User;
use App\Models\UserInvitation;
use App\Models\UserStatus;
use App\Notifications\UserInvitationNotification;
use Illuminate\Support\Facades\Notification;

// Spec 001 (T018, research R10.10, aclaración 3, FR-022): la invitación de un
// administrador creado por la carga masiva dice a qué empresa da acceso, quién
// la registró y qué hacer si no la reconoce. La invitación normal no cambia.
// Prefijo `gaim`.

beforeEach(function () {
    config(['app.name' => 'EcoLink 360', 'app.frontend_url' => 'https://app.ecolink.test']);
});

/** @return array{generator_legal_name: string, generator_tax_id: string, registered_by: string} */
function gaimContext(array $overrides = []): array
{
    return $overrides + ['generator_legal_name' => 'Generador Nuevo S.A.S.', 'generator_tax_id' => '900111222', 'registered_by' => 'Subgestor Uno S.A.S.'];
}

function gaimHtml(UserInvitationNotification $notification): string
{
    return (string) $notification->toMail(User::factory()->make())->render();
}

test('spec 001 FR-022 la invitación de la carga masiva nombra la empresa, su NIT y quién la registró', function () {
    $html = gaimHtml(new UserInvitationNotification('token-abc', now()->addDays(30), gaimContext()));

    expect($html)->toContain('Esta invitación te da acceso como administrador de Generador Nuevo S.A.S. (NIT 900111222), registrada en EcoLink por Subgestor Uno S.A.S..')
        ->toContain('Si no reconoces esta empresa, no aceptes la invitación y avisa a soporte.')
        ->toContain('accept-invitation?token=token-abc');
});

test('spec 001 FR-022 la invitación normal conserva su texto, sin las líneas de la carga masiva', function () {
    $html = gaimHtml(new UserInvitationNotification('token-abc', now()->addDays(7)));

    expect($html)->toContain('Un administrador te ha invitado a crear tu cuenta en EcoLink 360.')
        ->toContain('Si no esperabas esta invitación, puedes ignorar este mensaje.')
        ->not->toContain('Esta invitación te da acceso como administrador de')
        ->not->toContain('Si no reconoces esta empresa');
});

test('spec 001 FR-022 la razón social y la organización del archivo se escapan: ni HTML ni Markdown se interpretan', function () {
    $hostile = 'Evil <a href="http://evil.test">clic</a> [Pague](http://evil.test) **URGENTE**';

    $html = gaimHtml(new UserInvitationNotification('token-abc', now()->addDays(30), gaimContext(['generator_legal_name' => $hostile, 'registered_by' => $hostile])));

    expect($html)->not->toMatch('/<a\s[^>]*evil\.test/')
        ->not->toContain('<strong>URGENTE</strong>')
        ->toContain('[Pague](http://evil.test) **URGENTE**');
});

test('spec 001 FR-022 issueFor() propaga el contexto del correo a la notificación', function () {
    Notification::fake();
    UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación', 'is_system' => true, 'is_active' => true]);
    $user = User::factory()->create(['user_status_id' => UserStatus::query()->where('code', 'PENDING_ACTIVATION')->value('id')]);

    UserInvitation::issueFor($user, null, 30, gaimContext());

    Notification::assertSentTo($user, UserInvitationNotification::class, function (UserInvitationNotification $notification) use ($user) {
        return str_contains((string) $notification->toMail($user)->render(), 'administrador de Generador Nuevo S.A.S. (NIT 900111222)');
    });
});
