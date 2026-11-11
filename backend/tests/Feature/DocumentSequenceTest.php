<?php

use App\Models\ManifestLoad;
use App\Models\Organization;
use App\Services\DocumentSequence;
use App\Services\ManifestLoadIssuer;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Spec 013 (P5, research R8, T022): consecutivo MAN-{año}-{000123} por
// organización transportadora y año, con reinicio anual y sin choques.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('P5: el primero devuelve 1 y los siguientes 2 y 3, sin saltos', function () {
    $organization = Organization::factory()->create();

    expect(DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026))->toBe(1)
        ->and(DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026))->toBe(2)
        ->and(DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026))->toBe(3);
});

test('P5: contadores independientes por organización y por año; el año nuevo empieza en 1', function () {
    [$a, $b] = Organization::factory()->count(2)->create()->all();

    DocumentSequence::next($a->id, 'MANIFEST_LOAD', 2026);
    DocumentSequence::next($a->id, 'MANIFEST_LOAD', 2026);

    expect(DocumentSequence::next($b->id, 'MANIFEST_LOAD', 2026))->toBe(1)
        ->and(DocumentSequence::next($a->id, 'MANIFEST_LOAD', 2027))->toBe(1)
        ->and(DocumentSequence::next($a->id, 'MANIFEST_LOAD', 2026))->toBe(3);
});

test('P5: si la transacción se revierte el número no se consume', function () {
    $organization = Organization::factory()->create();
    DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026);

    DB::beginTransaction();
    expect(DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026))->toBe(2);
    DB::rollBack();

    expect(DocumentSequence::next($organization->id, 'MANIFEST_LOAD', 2026))->toBe(2);
});

test('P5: fuera de una transacción lanza LogicException', function () {
    config(['database.connections.pgsql_sequence_outside' => config('database.connections.'.config('database.default'))]);

    try {
        expect(fn () => DocumentSequence::next(1, 'MANIFEST_LOAD', 2026, 'pgsql_sequence_outside'))->toThrow(LogicException::class);
    } finally {
        DB::purge('pgsql_sequence_outside');
    }
});

test('P5: formato MAN-{año}-{NNNNNN}; pasa a 7 dígitos sin romper', function () {
    $carrier = Organization::factory()->create(['timezone' => 'America/Bogota']);
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');

    expect(ManifestLoadIssuer::generateManifestNumber($carrier))->toBe('MAN-2026-000001');

    DB::table('document_sequences')->where('organization_id', $carrier->id)->update(['last_value' => 999999]);

    expect(ManifestLoadIssuer::generateManifestNumber($carrier))->toBe('MAN-2026-1000000');
});

test('P5: el año sale de la zona horaria de la transportadora (31-12 23:30 en Bogotá = 04:30 UTC del 1-1)', function () {
    $bogota = Organization::factory()->create(['timezone' => 'America/Bogota']);
    $utc = Organization::factory()->create(['timezone' => 'UTC']);
    Carbon::setTestNow('2027-01-01 04:30:00 UTC');

    expect(ManifestLoadIssuer::generateManifestNumber($bogota))->toBe('MAN-2026-000001')
        ->and(ManifestLoadIssuer::generateManifestNumber($utc))->toBe('MAN-2027-000001');
});

test('P5/D-MAN-03: un número aleatorio viejo no choca con los nuevos', function () {
    $carrier = Organization::factory()->create();
    ManifestLoad::factory()->create(['tenant_organization_id' => $carrier->id, 'manifest_number' => "MAN-{$carrier->id}-AB12CD34"]);

    $number = ManifestLoadIssuer::generateManifestNumber($carrier);
    ManifestLoad::factory()->create(['tenant_organization_id' => $carrier->id, 'manifest_number' => $number]);

    expect($number)->toMatch('/^MAN-\d{4}-\d{6}$/')
        ->and(ManifestLoad::query()->where('tenant_organization_id', $carrier->id)->count())->toBe(2);
});

/*
 * Concurrencia real (R8): dos conexiones propias, fuera de la transacción de
 * RefreshDatabase, con commits reales. Los datos que crean se borran al final.
 */
test('P5/R8: dos transacciones concurrentes de la misma organización y año se serializan; otra organización no espera', function () {
    $base = config('database.connections.'.config('database.default'));
    config(['database.connections.seq_b' => $base, 'database.connections.seq_c' => $base]);
    $b = DB::connection('seq_b');
    $c = DB::connection('seq_c');
    $suffix = substr(uniqid(), -8);
    $statusId = $b->table('organization_statuses')->insertGetId(['code' => "SEQ_{$suffix}", 'name' => "Seq {$suffix}"]);
    $orgOne = $b->table('organizations')->insertGetId(['legal_name' => 'Seq uno', 'tax_id' => "9{$suffix}1", 'organization_status_id' => $statusId]);
    $orgTwo = $b->table('organizations')->insertGetId(['legal_name' => 'Seq dos', 'tax_id' => "9{$suffix}2", 'organization_status_id' => $statusId]);

    try {
        $b->beginTransaction();
        expect(DocumentSequence::next($orgOne, 'MANIFEST_LOAD', 2026, 'seq_b'))->toBe(1);

        // C espera el bloqueo de B: con lock_timeout, falla en vez de recibir el mismo número.
        $c->beginTransaction();
        $c->statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => DocumentSequence::next($orgOne, 'MANIFEST_LOAD', 2026, 'seq_c'))
            ->toThrow(QueryException::class, 'lock timeout');
        $c->rollBack();

        // Otra organización no espera.
        $c->beginTransaction();
        $c->statement("SET LOCAL lock_timeout = '300ms'");
        expect(DocumentSequence::next($orgTwo, 'MANIFEST_LOAD', 2026, 'seq_c'))->toBe(1);
        $c->commit();

        $b->commit();

        $c->beginTransaction();
        expect(DocumentSequence::next($orgOne, 'MANIFEST_LOAD', 2026, 'seq_c'))->toBe(2);
        $c->commit();
    } finally {
        foreach ([$b, $c] as $connection) {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        }

        $b->table('document_sequences')->whereIn('organization_id', [$orgOne, $orgTwo])->delete();
        $b->table('organizations')->whereIn('id', [$orgOne, $orgTwo])->delete();
        $b->table('organization_statuses')->where('id', $statusId)->delete();
        DB::purge('seq_b');
        DB::purge('seq_c');
    }
});
