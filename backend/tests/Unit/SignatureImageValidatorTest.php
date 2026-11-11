<?php

use App\Services\SignatureImageValidator;
use Illuminate\Validation\ValidationException;

// Spec 013 (research R3.2, FR-007, T024): la firma es un PNG real, con
// tamaño y dimensiones acotados, con trazo, y se recodifica con GD.

function signatureFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/signatures/{$name}"));
}

function signatureDataUri(string $name, string $mime = 'image/png'): string
{
    return "data:{$mime};base64,".base64_encode(signatureFixture($name));
}

function signatureError(string $dataUri): ?string
{
    try {
        SignatureImageValidator::validate($dataUri);
    } catch (ValidationException $exception) {
        return $exception->errors()['signature_png'][0] ?? null;
    }

    return null;
}

test('R3.2: un PNG válido devuelve los bytes recodificados y su SHA-256', function () {
    $result = SignatureImageValidator::validate(signatureDataUri('valid.png'));

    expect($result['bytes'])->toStartWith("\x89PNG\r\n\x1a\n")
        ->and($result['sha256'])->toBe(hash('sha256', $result['bytes']))
        ->and($result['width'])->toBe(900)
        ->and($result['height'])->toBe(300)
        ->and(getimagesizefromstring($result['bytes'])[2])->toBe(IMAGETYPE_PNG);
});

test('FR-007: una firma vacía o un punto aislado -> "Dibuje la firma dentro del recuadro"', function (string $fixture) {
    expect(signatureError(signatureDataUri($fixture)))->toContain('Dibuje la firma dentro del recuadro');
})->with(['empty.png', 'dot.png']);

test('R3.2: dimensiones fuera de rango', function () {
    expect(signatureError(signatureDataUri('tiny.png')))->toContain('Tamaño de imagen no válido');
});

test('R3.2: demasiado grande', function () {
    expect(signatureError(signatureDataUri('huge.png')))->toContain('demasiado grande');
});

test('R3.2: un JPEG renombrado o un SVG no es un PNG', function (string $fixture, string $mime) {
    expect(signatureError(signatureDataUri($fixture, $mime)))->toContain('debe ser una imagen PNG');
})->with([
    ['fake.png', 'image/png'],
    ['signature.svg', 'image/png'],
    ['signature.svg', 'image/svg+xml'],
]);

test('R3.2: un prefijo distinto de data:image/png;base64, se rechaza', function (string $value) {
    expect(signatureError($value))->toContain('debe ser una imagen PNG');
})->with([
    'sin prefijo' => fn () => base64_encode(signatureFixture('valid.png')),
    'otro mime' => fn () => 'data:image/jpeg;base64,'.base64_encode(signatureFixture('valid.png')),
    'base64 inválido' => fn () => 'data:image/png;base64,@@@###',
]);

test('R3.2: el PNG políglota se acepta pero sin el chunk tEXt ni el <script>', function () {
    expect(signatureFixture('polyglot.png'))->toContain('tEXt')->toContain('<script>');

    $result = SignatureImageValidator::validate(signatureDataUri('polyglot.png'));

    expect($result['bytes'])->not->toContain('tEXt')
        ->and($result['bytes'])->not->toContain('<script>')
        ->and($result['bytes'])->not->toContain('<?php');
});
