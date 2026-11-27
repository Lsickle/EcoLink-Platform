<?php

use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use App\Models\SecurityLog;
use App\Notifications\Inbox\InboxMessage;
use App\Services\Notifications\TemplateRenderer;
use App\Services\Notifications\TemplateRenderException;

// Spec 023 (T006; research R3; FR-005, FR-006, FR-008): validación de
// variables al guardar y render con respaldo al texto por defecto.

function nt23RendererEvent(array $attributes = []): NotificationEvent
{
    return NotificationEvent::factory()->create([
        'code' => 'certificate.available',
        'default_title' => 'Certificado disponible',
        'default_body' => 'Ya puede consultar el certificado {certificate_code} de {gestor}.',
        'exposed_variables' => [
            ['name' => 'certificate_code', 'description' => 'Código', 'example' => 'CER-1'],
            ['name' => 'gestor', 'description' => 'Gestor', 'example' => 'Gestor Norte'],
        ],
        ...$attributes,
    ]);
}

function nt23RendererMessage(array $params = ['certificate_code' => 'CER-2026-000001', 'gestor' => 'Gestor Norte']): InboxMessage
{
    return new InboxMessage('certificate.available', $params, 'CERTIFICATE', null, null, 'certificate.available:x');
}

test('spec 023 FR-006: validate acepta solo variables de la lista del aviso', function () {
    expect(TemplateRenderer::validate('Certificado {certificate_code} de {gestor}', ['certificate_code', 'gestor']))->toBe([])
        ->and(TemplateRenderer::validate('Sin variables', ['gestor']))->toBe([])
        ->and(TemplateRenderer::validate('Hola {persona} y {gestor} y {otra}', ['gestor']))->toBe(['persona', 'otra'])
        ->and(TemplateRenderer::validate('{persona} {persona}', []))->toBe(['persona']);
});

test('spec 023 FR-006: validate rechaza llaves mal formadas', function () {
    expect(TemplateRenderer::validate('Abierta {gestor', ['gestor']))->toBe(['{'])
        ->and(TemplateRenderer::validate('Cerrada gestor}', ['gestor']))->toBe(['}'])
        ->and(TemplateRenderer::validate('Mayúsculas {Gestor}', ['gestor']))->toBe(['Gestor'])
        ->and(TemplateRenderer::validate('Vacía {}', ['gestor']))->toBe([''])
        ->and(TemplateRenderer::validate('Anidada {{gestor}}', ['gestor']))->toBe(['{', '}']);
});

test('spec 023 FR-005: render reemplaza las variables en una sola línea, sin reinterpretar los valores', function () {
    expect(TemplateRenderer::render("Hola  {gestor}\n({certificate_code})", ['gestor' => '  Gestor {certificate_code} ', 'certificate_code' => 'CER-1']))
        ->toBe('Hola Gestor {certificate_code} (CER-1)');
});

test('spec 023 FR-008: render falla si falta un parámetro', function () {
    TemplateRenderer::render('Hola {gestor}', []);
})->throws(TemplateRenderException::class);

test('spec 023 FR-009: con la plantilla igual al texto por defecto, el resultado es idéntico al de la spec 022', function () {
    $event = nt23RendererEvent();
    $template = NotificationTemplate::factory()->create(['notification_event_id' => $event->id, 'title' => $event->default_title, 'body' => $event->default_body]);
    $message = nt23RendererMessage();

    expect(TemplateRenderer::renderWithFallback($template, $event, $message))->toBe([
        'title' => $message->renderTitle($event->default_title),
        'body' => $message->renderBody($event->default_body),
    ])->and(SecurityLog::query()->count())->toBe(0);
});

test('spec 023 FR-004: usa el texto vigente de la plantilla', function () {
    $event = nt23RendererEvent();
    $template = NotificationTemplate::factory()->create(['notification_event_id' => $event->id, 'title' => 'Listo {certificate_code}', 'body' => '{gestor} emitió {certificate_code}.']);

    expect(TemplateRenderer::renderWithFallback($template, $event, nt23RendererMessage()))
        ->toBe(['title' => 'Listo CER-2026-000001', 'body' => 'Gestor Norte emitió CER-2026-000001.']);
});

test('spec 023 FR-008: sin plantilla usa el texto por defecto sin registrar fallo', function () {
    $event = nt23RendererEvent();

    expect(TemplateRenderer::renderWithFallback(null, $event, nt23RendererMessage())['title'])->toBe('Certificado disponible')
        ->and(SecurityLog::query()->count())->toBe(0);
});

test('spec 023 FR-008: una variable que el aviso ya no expone, un parámetro faltante, un texto vacío o demasiado largo usan el texto por defecto y se registran', function (string $title, string $body, array $params, string $reason) {
    $event = nt23RendererEvent();
    $template = NotificationTemplate::factory()->create(['notification_event_id' => $event->id, 'title' => $title, 'body' => $body, 'version' => 3]);
    $message = nt23RendererMessage($params);

    expect(TemplateRenderer::renderWithFallback($template, $event, $message))->toBe([
        'title' => $message->renderTitle($event->default_title),
        'body' => $message->renderBody($event->default_body),
    ]);

    $log = SecurityLog::query()->sole();
    expect($log->event_type)->toBe('NOTIFICATION_TEMPLATE_RENDER_FAILED')
        ->and($log->result)->toBe('FAILURE')
        ->and($log->metadata)->toEqual(['event_code' => 'certificate.available', 'template_version' => 3, 'reason' => $reason]);
})->with([
    'variable retirada' => ['T {placa}', 'B', ['certificate_code' => 'C', 'gestor' => 'G'], 'UNKNOWN_VARIABLE'],
    'parámetro faltante' => ['T {gestor}', 'B', ['certificate_code' => 'C'], 'MISSING_PARAMETER'],
    'título vacío al armarse' => ['{gestor}', 'B', ['certificate_code' => 'C', 'gestor' => '  '], 'EMPTY'],
    'cuerpo demasiado largo' => ['T', '{gestor}', ['certificate_code' => 'C', 'gestor' => str_repeat('x', 501)], 'TOO_LONG'],
]);
