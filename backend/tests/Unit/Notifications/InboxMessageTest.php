<?php

use App\Notifications\Inbox\InboxMessage;

// Spec 022 (T005, research R5, FR-002): el mensaje de la bandeja es un valor
// inmutable; renderiza el texto del catálogo con parámetros limitados y solo
// acepta rutas web relativas.

function inboxMessage(array $overrides = []): InboxMessage
{
    $values = array_replace([
        'eventCode' => 'certificate.available',
        'params' => ['certificate_code' => 'CER-2026-000004', 'gestor' => 'Gestor Planta Norte'],
        'entityType' => 'CERTIFICATE',
        'entityUuid' => '9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60',
        'href' => '/admin/certificates/9b1c7c5e-6f0a-4b1e-9d1a-1c2b3d4e5f60',
        'eventKey' => 'certificate.available:9b1c:v1',
    ], $overrides);

    return new InboxMessage(...$values);
}

test('spec 022 R5: renderiza las variables del texto del catálogo', function () {
    expect(inboxMessage()->renderTitle('Certificado disponible'))->toBe('Certificado disponible')
        ->and(inboxMessage()->renderBody('Ya puede consultar el certificado {certificate_code} de {gestor}.'))
        ->toBe('Ya puede consultar el certificado CER-2026-000004 de Gestor Planta Norte.');
});

test('spec 022 R5: una variable sin valor queda vacía y los saltos de línea se aplanan', function () {
    $message = inboxMessage(['params' => ['gestor' => "Gestor\nNorte  \t Sur"]]);

    expect($message->renderBody('{certificate_code}|{gestor}'))->toBe('|Gestor Norte Sur');
});

test('spec 022 R5: el título se corta a 200 caracteres y el cuerpo a 500', function () {
    $message = inboxMessage(['params' => ['gestor' => str_repeat('a', 900)]]);

    expect(mb_strlen($message->renderTitle('{gestor}')))->toBe(200)
        ->and(mb_strlen($message->renderBody('{gestor}')))->toBe(500)
        ->and($message->renderBody('{gestor}'))->toEndWith('…');
});

test('spec 022 R5: rechaza un href absoluto, protocolo relativo o sin barra inicial', function (string $href) {
    expect(fn () => inboxMessage(['href' => $href]))->toThrow(InvalidArgumentException::class);
})->with(['https://evil.test/x', '//evil.test/x', 'admin/wastes/1', '/\\evil.test', "/admin\nx", 'javascript:alert(1)']);

test('spec 022 R5: acepta un href relativo o ninguno', function () {
    expect(inboxMessage(['href' => null])->href)->toBeNull()
        ->and(inboxMessage(['href' => '/admin/service-requests/12'])->href)->toBe('/admin/service-requests/12');
});

test('spec 022 FR-003: una clave de evento mayor de 200 caracteres se acorta de forma determinista', function () {
    $long = 'collection.reassigned:'.str_repeat('x', 300);

    expect(mb_strlen(inboxMessage(['eventKey' => $long])->eventKey))->toBeLessThanOrEqual(200)
        ->and(inboxMessage(['eventKey' => $long])->eventKey)->toBe(inboxMessage(['eventKey' => $long])->eventKey)
        ->and(inboxMessage(['eventKey' => 'corta:1'])->eventKey)->toBe('corta:1');
});

test('spec 022 FR-003: rechaza una clave de evento vacía', function () {
    expect(fn () => inboxMessage(['eventKey' => '  ']))->toThrow(InvalidArgumentException::class);
});
