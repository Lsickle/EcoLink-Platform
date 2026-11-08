<?php

use App\Models\User;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\Support\MailBlock;
use App\Notifications\Support\MailLogo;
use App\Notifications\UserInvitationNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

// Plantilla de correo EcoLink 360 (2026-11-08): reemplaza la de Laravel por
// una con la marca (nombre y logo), encabezado, pie, y bloques con formato
// (tabla de datos, viñetas, código destacado). Prefijo `mtpl`.

beforeEach(function () {
    config(['app.name' => 'EcoLink 360', 'app.url' => 'https://api.ecolink.test', 'app.frontend_url' => 'https://app.ecolink.test']);
});

function mtplHtml(MailMessage $mail): string
{
    return (string) $mail->render();
}

test('la plantilla lleva el nombre y el logo de EcoLink 360, en español y sin rastros de Laravel', function () {
    $html = mtplHtml((new MailMessage)->greeting('Hola,')->line('Texto de prueba.')->action('Ver la solicitud', 'https://app.ecolink.test/x'));

    expect($html)->toContain('EcoLink 360')
        ->toContain('src="'.MailLogo::url().'"')
        ->toContain('Saludos,')
        ->toContain('Este es un mensaje automático')
        ->toContain('© '.date('Y').' EcoLink 360')
        ->toContain('href="https://app.ecolink.test"')
        ->toContain('Si el botón «Ver la solicitud» no funciona')
        ->not->toContain('Laravel')
        ->not->toContain('Regards')
        ->not->toContain('All rights reserved');
});

test('la plantilla incluye el texto de vista previa con la primera línea de texto del correo', function () {
    $html = mtplHtml((new MailMessage)->line(MailBlock::note('Bloque'))->line('La planta programó la recepción \# 12.'));

    expect($html)->toMatch('/class="preheader"[^>]*>\s*La planta programó la recepción # 12\./');
});

test('MailBlock::details arma una tabla de datos y omite las filas vacías', function () {
    $html = mtplHtml((new MailMessage)->line(MailBlock::details(['Solicitud' => 'SD-0001', 'Horario anterior' => null, 'Sede' => 'Planta Norte'], 'Detalle de la cita')));

    expect($html)->toContain('Detalle de la cita')
        ->toMatch('/<td class="details-label"[^>]*>Solicitud<\/td>\s*<td class="details-value"[^>]*>SD-0001<\/td>/')
        ->toContain('Planta Norte')
        ->not->toContain('Horario anterior');
});

test('MailBlock escapa el texto de otra organización: ni HTML ni Markdown se interpretan', function () {
    $hostile = "Evil <a href=\"http://evil.test\">clic</a> [Pague](http://evil.test) **URGENTE**\n\n## Título";

    $html = mtplHtml((new MailMessage)
        ->line(MailBlock::details(['Generador' => $hostile]))
        ->line(MailBlock::bullets([$hostile]))
        ->line(MailBlock::note($hostile)));

    // El inliner de CSS re-serializa el texto (`&quot;` vuelve a `"`), pero
    // sigue siendo texto: no hay ninguna etiqueta <a> hacia evil.test.
    expect($html)->not->toMatch('/<a\s[^>]*evil\.test/')
        ->not->toContain('<strong>URGENTE</strong>')
        ->not->toContain('<h2')
        ->toContain('[Pague](http://evil.test) **URGENTE** ## Título')
        ->toContain('&lt;a href="http://evil.test"&gt;');
});

test('MailBlock::bullets arma una lista con viñetas', function () {
    $html = mtplHtml((new MailMessage)->line(MailBlock::bullets(['Corregirlo', 'Inactivarlo'])));

    expect($html)->toMatch('/<ul class="bullets"[^>]*>\s*<li[^>]*>Corregirlo<\/li>\s*<li[^>]*>Inactivarlo<\/li>\s*<\/ul>/');
});

test('el correo de recuperación muestra el código destacado', function () {
    $html = mtplHtml((new PasswordRecoveryCodeNotification('482913', 15))->toMail(User::factory()->make()));

    expect($html)->toMatch('/<div class="code-value"[^>]*>482913<\/div>/');
});

test('al enviarse, el logo va incrustado una sola vez y la versión de texto plano es legible', function () {
    Notification::route('mail', 'persona@correo.test')
        ->notifyNow(new UserInvitationNotification('token-abc', now()->addDay()));

    $sent = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $images = collect($sent->getAttachments())->filter(fn ($part) => $part->getMediaSubtype() === 'png');

    expect($images)->toHaveCount(1)
        ->and($sent->getHtmlBody())->toContain('src="cid:')
        ->and($sent->getHtmlBody())->not->toContain(MailLogo::url())
        ->and($sent->getFrom()[0]->getName())->toBe(config('mail.from.name'));

    $text = $sent->getTextBody();
    expect($text)->not->toContain('<')
        ->toContain('Activar mi cuenta')
        ->toContain('EcoLink 360');
});

test('la versión de texto plano convierte una tabla de datos en "Etiqueta: valor"', function () {
    $mail = (new MailMessage)->line(MailBlock::details(['Solicitud' => 'SD-0001', 'Sede' => 'Planta Norte']))->line(MailBlock::bullets(['Uno', 'Dos']));

    $text = (string) app(\Illuminate\Mail\Markdown::class)->renderText($mail->markdown, $mail->data());

    expect($text)->toContain('Solicitud: SD-0001')
        ->toContain('Sede: Planta Norte')
        ->toContain('- Uno')
        ->toContain('- Dos')
        ->not->toContain('<td');
});
