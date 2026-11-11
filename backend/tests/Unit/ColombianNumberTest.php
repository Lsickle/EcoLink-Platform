<?php

use App\Services\ColombianNumber;

// Spec 013 (prueba en el navegador): en Colombia "24.000" se lee como
// veinticuatro mil. Las cantidades del PDF van con miles "." y decimal ",",
// sin ceros sobrantes.

test('formato colombiano sin ceros sobrantes', function (mixed $value, string $expected) {
    expect(ColombianNumber::format($value))->toBe($expected);
})->with([
    ['24.000', '24'],
    [24, '24'],
    ['24.500', '24,5'],
    ['1234.125', '1.234,125'],
    ['0.250', '0,25'],
    ['1000000', '1.000.000'],
    ['0.000', '0'],
]);

test('null o vacío -> null', function () {
    expect(ColombianNumber::format(null))->toBeNull()
        ->and(ColombianNumber::format(''))->toBeNull();
});
