<?php

use App\Notifications\Contracts\MasksMailHistory;
use App\Notifications\InvitationRevokedNotification;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\PasswordResetConfirmationNotification;
use App\Notifications\UserInvitationNotification;
use App\Services\MailHistory\SecretMasker;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

// Spec 024 (T006; FR-003, RN-NOT-157, RTX-006, Clarification 6; research R3):
// los secretos de los correos de cuenta y seguridad se enmascaran ANTES de
// guardarse: valores exactos de `MasksMailHistory::mailSecrets()` más un
// filtro genérico de URLs con token/firma/código y de códigos de 6 dígitos.

/** El texto tal como lo arma `MailChannel` (la parte text/plain del correo). */
function mh24RenderedText(Notification $notification): string
{
    $mail = $notification->toMail(new AnonymousNotifiable);

    return (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());
}

test('spec 024 FR-003: las cuatro clases de cuenta y seguridad implementan MasksMailHistory', function (Notification $notification) {
    expect($notification)->toBeInstanceOf(MasksMailHistory::class);
})->with([
    'invitación' => fn () => new UserInvitationNotification('tok', Carbon::now()),
    'invitación anulada' => fn () => new InvitationRevokedNotification('Acme', '900123456', 'Ana'),
    'código de recuperación' => fn () => new PasswordRecoveryCodeNotification('123456', 15),
    'confirmación' => fn () => new PasswordResetConfirmationNotification,
]);

test('spec 024 FR-003: la invitación no guarda el token del enlace de activación', function () {
    $token = 'Xy9AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcd';
    $notification = new UserInvitationNotification($token, Carbon::parse('2026-12-01 15:00', 'UTC'));
    $text = mh24RenderedText($notification);

    expect($text)->toContain($token);

    $masked = SecretMasker::mask($text, $notification->mailSecrets());

    expect($masked)->not->toContain($token)
        ->and($masked)->not->toContain('token=')
        ->and($masked)->toContain('••••')
        ->and($masked)->toContain('Activar mi cuenta');
});

test('spec 024 FR-003: el correo de recuperación no guarda el código', function () {
    $notification = new PasswordRecoveryCodeNotification('483920', 15);
    $text = mh24RenderedText($notification);

    expect($text)->toContain('483920');

    $masked = SecretMasker::mask($text, $notification->mailSecrets());

    expect($masked)->not->toContain('483920')
        ->and($masked)->toContain('••••')
        ->and($masked)->toContain('vence en 15 minutos');
});

test('spec 024 FR-003: la confirmación de cambio y la invitación anulada no pierden contenido', function () {
    $confirmation = new PasswordResetConfirmationNotification;
    $revoked = new InvitationRevokedNotification('Acme SAS', '900123456', 'Ana Pérez');

    expect(SecretMasker::mask(mh24RenderedText($confirmation), $confirmation->mailSecrets()))->toContain('fue restablecida correctamente')
        ->and(SecretMasker::mask(mh24RenderedText($revoked), $revoked->mailSecrets()))->toContain('900123456');
});

test('spec 024 FR-003: el filtro genérico oculta URLs con token, firma, código o vencimiento y códigos de 6 dígitos', function () {
    $text = "Entre: https://app.example.com/reset?code=abc&x=1\n"
        .'Firmado: https://app.example.com/verify/5?expires=1700000000&signature=deadbeef'."\n"
        .'Token: http://app.example.com/accept?TOKEN=zzz'."\n"
        .'Su código es 123456.'."\n"
        .'NIT 900123456, fecha 26/11/2026 10:30, sin enlace secreto: https://app.example.com/admin/certificates';

    $masked = SecretMasker::mask($text);

    expect($masked)->not->toContain('code=abc')
        ->and($masked)->not->toContain('signature=deadbeef')
        ->and($masked)->not->toContain('TOKEN=zzz')
        ->and($masked)->not->toContain('123456.')
        ->and($masked)->toContain('900123456')
        ->and($masked)->toContain('26/11/2026 10:30')
        ->and($masked)->toContain('https://app.example.com/admin/certificates');
});

test('spec 024 FR-003: los valores exactos también se ocultan codificados en URL', function () {
    $secret = 'a+b/c=d';

    expect(SecretMasker::mask('x '.rawurlencode($secret).' y '.urlencode($secret).' z '.$secret, [$secret]))
        ->not->toContain(rawurlencode($secret))
        ->not->toContain(urlencode($secret))
        ->not->toContain($secret);
});

test('spec 024 FR-003: sin filtro genérico solo se ocultan los valores exactos', function () {
    expect(SecretMasker::mask('Código 123456 y secreto s3cr3t', ['s3cr3t'], generic: false))
        ->toBe('Código 123456 y secreto ••••');
});
