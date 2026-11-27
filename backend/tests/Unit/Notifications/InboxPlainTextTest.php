<?php

use App\Rules\InboxPlainText;

// Spec 023 (revisión de seguridad M2, B1, B2; FR-005): el texto de la bandeja
// es texto plano sin enlaces: ni direcciones web, ni correos, ni dominios;
// UTF-8 válido y sin caracteres de control ni de dirección.

test('spec 023 M2: rechaza direcciones web, correos y dominios', function (string $text) {
    expect(InboxPlainText::violation($text))->toBe(InboxPlainText::LINK_MESSAGE);
})->with([
    'http' => ['Entre a http://malo.test/x'],
    'https' => ['Vea HTTPS://ejemplo'],
    'www' => ['Visite www.ejemplo'],
    'correo' => ['Escriba a soporte@ecolink.co'],
    'correo sin dominio' => ['Escriba a algo@dominio'],
    'dominio .co' => ['Entre a ejemplo.co ya'],
    'dominio x.com' => ['x.com'],
    'subdominio' => ['portal.ecolink.com.co'],
    'dominio con mayúsculas' => ['Vea EJEMPLO.COM'],
    'dominio al final de frase' => ['Consulte ejemplo.org.'],
]);

test('spec 023 M2: no rechaza códigos de negocio, números, abreviaturas ni variables', function (string $text) {
    expect(InboxPlainText::violation($text))->toBeNull();
})->with([
    'certificado' => ['Ya puede consultar el certificado CER-2026-000001 de {gestor}.'],
    'solicitud' => ['Solicitud SR-23-ITIEVR9E y SOL-12-K4P2QX7M en RUTA-12-H7D3LQ2A'],
    'residuo' => ['El residuo Aceite usado (RES-0001) quedó listo.'],
    'número con puntos' => ['Se recibieron 1.250 kg; tolerancia 2.5 %.'],
    'razón social' => ['Gestión Ambiental S.A.S. aprobó la solicitud.'],
    'fin de frase pegado a variable' => ['Lo pidió {requester}.Revise el residuo {waste}.'],
    'variables y signos' => ['{generator} envió {request_code}: revísela.'],
]);

test('spec 023 B1: rechaza UTF-8 inválido', function () {
    expect(InboxPlainText::violation("Hola \xC3\x28"))->toBe(InboxPlainText::ENCODING_MESSAGE);
});

test('spec 023 B2: rechaza caracteres de control y de dirección, no los saltos de línea ni el ZWJ', function () {
    foreach (["a\x07b", "a\u{0085}b", "a\u{202E}b", "a\u{2066}b", "a\u{2069}b", "a\x7Fb"] as $text) {
        expect(InboxPlainText::violation($text))->toBe(InboxPlainText::CONTROL_MESSAGE);
    }

    expect(InboxPlainText::violation("Línea 1\nLínea 2\r\n\tfin"))->toBeNull()
        ->and(InboxPlainText::violation("Equipo \u{1F468}\u{200D}\u{1F469}"))->toBeNull();
});
