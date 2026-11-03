<?php

use App\Services\TaxIdNormalizer;

// Normalización de la identificación de organizaciones (spec
// 002-normalizacion-nit, hallazgo #11 de especialista-seguridad, 2026-11-03):
// RN-002 debe comparar números, no formatos. Los vectores del dígito de
// verificación son los mismos que usa el gemelo del frontend
// (`frontend/packages/app/features/admin/taxId.test.ts`), así ambas
// implementaciones no divergen.

dataset('nit check digits', [
    'cálculo a mano (research §1)' => ['900123456', 8],
    'Bancolombia' => ['890903938', 8],
    'Ecopetrol' => ['899999068', 1],
    'DIAN' => ['800197268', 4],
    'dígito 0' => ['900000009', 0],
    'persona natural de 10 dígitos' => ['1127607127', 5],
]);

test('calcula el dígito de verificación del NIT con el algoritmo de la DIAN', function (string $base, int $checkDigit) {
    expect(TaxIdNormalizer::checkDigit($base))->toBe($checkDigit);
})->with('nit check digits');

test('un NIT se guarda como su número base, sin separadores ni dígito de verificación', function (string $raw) {
    expect(TaxIdNormalizer::normalize('NIT', $raw))->toBe('900123456');
})->with(['900123456', '900.123.456', ' 900 123 456 ', '900123456-8', '900.123.456-8', '900.123.456 - 8']);

test('sin guion, todos los dígitos son el número base (puede ser el NIT de 10 dígitos de una persona natural)', function () {
    expect(TaxIdNormalizer::normalize('NIT', '1127607127'))->toBe('1127607127');
});

test('rechaza un NIT con dígito de verificación que no corresponde', function () {
    expect(TaxIdNormalizer::normalize('NIT', '900123456-1'))->toBeNull()
        ->and(TaxIdNormalizer::errorFor('NIT', '900123456-1'))->toBe('El dígito de verificación no corresponde a este NIT.');
});

test('la migración puede omitir la comprobación del dígito de verificación ya guardado', function () {
    expect(TaxIdNormalizer::normalize('NIT', '900123456-1', verifyCheckDigit: false))->toBe('900123456');
});

test('rechaza un NIT con caracteres no permitidos o de longitud inválida', function (string $raw, string $message) {
    expect(TaxIdNormalizer::normalize('NIT', $raw))->toBeNull()
        ->and(TaxIdNormalizer::errorFor('NIT', $raw))->toBe($message);
})->with([
    'letras' => ['90012A456', 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'],
    'dígito de verificación de dos cifras' => ['900123456-81', 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'],
    'vacío' => ['  ', 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.'],
    'una sola cifra' => ['9', 'El NIT debe tener entre 2 y 15 dígitos.'],
    'demasiado largo' => ['1234567890123456', 'El NIT debe tener entre 2 y 15 dígitos.'],
]);

test('una cédula se guarda solo con dígitos', function (string $type) {
    expect(TaxIdNormalizer::normalize($type, '1.127.607.127'))->toBe('1127607127')
        ->and(TaxIdNormalizer::errorFor($type, '1.127.607.127'))->toBeNull();
})->with(['CC', 'CE']);

test('rechaza una cédula con letras, guion o más de 10 dígitos', function (string $type, string $raw) {
    expect(TaxIdNormalizer::normalize($type, $raw))->toBeNull()
        ->and(TaxIdNormalizer::errorFor($type, $raw))->toBe(
            $type === 'CC'
                ? 'La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.'
                : 'La cédula de extranjería solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.'
        );
})->with([
    ['CC', '11276A'],
    ['CC', '1127607127-5'],
    ['CC', '12345678901'],
    ['CE', '12345678901'],
]);

test('pasaporte y Tax ID quedan en mayúsculas, sin espacios y conservando los guiones', function (string $type) {
    expect(TaxIdNormalizer::normalize($type, ' ab 12-3456789 '))->toBe('AB12-3456789');
})->with(['Pasaporte', 'Tax ID']);

test('rechaza un pasaporte o Tax ID con símbolos o vacío', function (string $raw) {
    expect(TaxIdNormalizer::normalize('Pasaporte', $raw))->toBeNull()
        ->and(TaxIdNormalizer::errorFor('Pasaporte', $raw))->toBe('La identificación solo puede contener letras, números y guiones (hasta 30 caracteres).');
})->with(['AB.123', 'AB/123', '---', '', str_repeat('A', 31)]);

test('la identificación de la organización Plataforma está reservada en cualquier tipo', function (string $type) {
    expect(TaxIdNormalizer::normalize($type, 'ecolink-platform'))->toBeNull()
        ->and(TaxIdNormalizer::errorFor($type, 'ecolink-platform'))->toBe('Esta identificación está reservada.');
})->with(['NIT', 'Pasaporte', 'Tax ID']);

test('un tipo desconocido no se normaliza: lo rechaza la validación del tipo', function () {
    expect(TaxIdNormalizer::normalize('XYZ', ' 123 '))->toBe('123')
        ->and(TaxIdNormalizer::errorFor('XYZ', ' 123 '))->toBeNull();
});

test('la clave de búsqueda convierte un NIT escrito con formato en el valor guardado', function (string $search, ?string $key) {
    expect(TaxIdNormalizer::searchKey($search))->toBe($key);
})->with([
    ['900.123.456-8', '900123456'],
    ['900 123 456', '900123456'],
    ['900123', '900123'],
    ['Industrias', null],
    ['900.123.456-81', null],
]);

// Hallazgo A (especialista-seguridad, 2026-11-03): `0900123456` era otro
// valor que `900123456`, y el 0 no altera el dígito de verificación.
test('quita los ceros a la izquierda de NIT, CC y CE', function (string $type, string $raw, string $stored) {
    expect(TaxIdNormalizer::normalize($type, $raw))->toBe($stored);
})->with([
    ['NIT', '0900123456', '900123456'],
    ['NIT', '00900.123.456-8', '900123456'],
    ['CC', '00123456', '123456'],
    ['CE', '0.123.456', '123456'],
]);

test('un valor que solo tiene ceros no es válido', function (string $type) {
    expect(TaxIdNormalizer::normalize($type, '000'))->toBeNull();
})->with(['NIT', 'CC', 'CE']);

// Hallazgo B (especialista-seguridad, 2026-11-03; decisión del usuario):
// `9001112227` puede ser `900111222` con el dígito de verificación pegado.
test('detecta un NIT de 10 dígitos que termina en el dígito de verificación de sus primeros 9', function (string $type, string $value, ?string $base) {
    expect(TaxIdNormalizer::attachedCheckDigitBase($type, $value))->toBe($base);
})->with([
    ['NIT', '9001234568', '900123456'],
    ['NIT', '9001234561', null],
    ['NIT', '900123456', null],
    ['CC', '9001234568', null],
]);
