<?php

use Illuminate\Validation\ValidationException;

/*
 * El resumen de un 422 con varios errores ("… (and 1 more error)") sale en
 * español. Visto en el navegador al enviar una solicitud de descargue sin
 * vehículo ni conductor (spec 009, FR-017).
 */
test('el resumen de un 422 con varios errores está en español', function () {
    $one = ValidationException::withMessages(['a' => ['Primero.'], 'b' => ['Segundo.']]);
    $many = ValidationException::withMessages(['a' => ['Primero.'], 'b' => ['Segundo.'], 'c' => ['Tercero.']]);

    expect($one->getMessage())->toBe('Primero. (y 1 error más)')
        ->and($many->getMessage())->toBe('Primero. (y 2 errores más)');
});
