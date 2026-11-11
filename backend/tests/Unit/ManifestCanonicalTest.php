<?php

use App\Services\ManifestLoadCanonical;
use Carbon\CarbonImmutable;

// Spec 013 (research R1.4–R1.5, T020): JSON canónico y huellas. Los vectores
// fijan el formato: si cambian, cambia la huella de todos los manifiestos.

function canonicalSignature(string $role, array $overrides = []): array
{
    return array_replace([
        'role' => $role,
        'signer_name' => $role === 'DRIVER' ? 'Pedro Gómez' : 'Ana Ruiz',
        'signer_document_type' => 'CC',
        'signer_document_number' => $role === 'DRIVER' ? '1012' : '52123456',
        'registered_contact' => $role === 'DRIVER',
        'signed_at' => '2026-11-12T15:24:10Z',
        'image_sha256' => str_repeat($role === 'DRIVER' ? 'd' : 'e', 64),
        'capture_mode' => 'ON_SITE',
        'remote_recorded_by' => null,
    ], $overrides);
}

test('R1.5: claves ordenadas de forma recursiva, tildes sin escapar, null explícito y listas en su orden', function () {
    $json = ManifestLoadCanonical::canonicalJson([
        'z' => ['b' => 2, 'a' => 'Bogotá D.C./Ñ'],
        'a' => null,
        'lines' => [['y' => 1, 'x' => '120.000'], ['x' => '5.500']],
    ]);

    expect($json)->toBe('{"a":null,"lines":[{"x":"120.000","y":1},{"x":"5.500"}],"z":{"a":"Bogotá D.C./Ñ","b":2}}');
});

test('R1.5: los decimales salen como cadena de 3 decimales y las fechas en UTC Z', function () {
    $json = ManifestLoadCanonical::canonicalJson([
        'quantity' => 120.0,
        'at' => CarbonImmutable::parse('2026-12-31 23:30:00', 'America/Bogota'),
    ]);

    expect($json)->toBe('{"at":"2027-01-01T04:30:00Z","quantity":"120.000"}');
});

test('R1.4: vector fijo de content_hash y document_hash', function () {
    $snapshot = ['manifest_number' => 'MAN-2026-000001', 'lines' => [['quantity' => '120.000', 'unit' => 'KG']]];

    $contentHash = ManifestLoadCanonical::contentHash($snapshot);
    expect($contentHash)->toBe('d944696cd59a13be72e1774034be5a034d6e960d033918daced2dc1d1fc2b475');

    $documentHash = ManifestLoadCanonical::documentHash($contentHash, [canonicalSignature('GENERATOR_REPRESENTATIVE'), canonicalSignature('DRIVER')]);
    $expectedJson = '{"content_hash":"'.$contentHash.'","signatures":['
        .'{"capture_mode":"ON_SITE","image_sha256":"'.str_repeat('e', 64).'","registered_contact":false,"remote_recorded_by":null,"role":"GENERATOR_REPRESENTATIVE","signed_at":"2026-11-12T15:24:10Z","signer_document_number":"52123456","signer_document_type":"CC","signer_name":"Ana Ruiz"},'
        .'{"capture_mode":"ON_SITE","image_sha256":"'.str_repeat('d', 64).'","registered_contact":true,"remote_recorded_by":null,"role":"DRIVER","signed_at":"2026-11-12T15:24:10Z","signer_document_number":"1012","signer_document_type":"CC","signer_name":"Pedro Gómez"}]}';

    expect($documentHash)->toBe(hash('sha256', $expectedJson));
});

test('R1.4: document_hash ordena las firmas por rol (encargado y conductor) sin importar el orden', function () {
    $contentHash = ManifestLoadCanonical::contentHash(['a' => 1]);

    expect(ManifestLoadCanonical::documentHash($contentHash, [canonicalSignature('DRIVER'), canonicalSignature('GENERATOR_REPRESENTATIVE')]))
        ->toBe(ManifestLoadCanonical::documentHash($contentHash, [canonicalSignature('GENERATOR_REPRESENTATIVE'), canonicalSignature('DRIVER')]));
});

test('R1.4: cambiar una cantidad cambia content_hash', function () {
    expect(ManifestLoadCanonical::contentHash(['lines' => [['quantity' => '120.000']]]))
        ->not->toBe(ManifestLoadCanonical::contentHash(['lines' => [['quantity' => '115.000']]]));
});

test('P9: capture_mode y remote_recorded_by entran en document_hash', function () {
    $contentHash = ManifestLoadCanonical::contentHash(['a' => 1]);
    $onSite = ManifestLoadCanonical::documentHash($contentHash, [canonicalSignature('GENERATOR_REPRESENTATIVE'), canonicalSignature('DRIVER')]);
    $remote = ManifestLoadCanonical::documentHash($contentHash, [
        canonicalSignature('GENERATOR_REPRESENTATIVE', ['capture_mode' => 'REMOTE', 'remote_recorded_by' => 'María López']),
        canonicalSignature('DRIVER'),
    ]);

    expect($remote)->not->toBe($onSite);
});
