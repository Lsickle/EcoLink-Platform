<?php

use App\Models\Organization;
use Database\Seeders\PlatformOrganizationSeeder;

// Migración `2026_11_03_000002_normalize_organizations_tax_id` (spec
// 002-normalizacion-nit, RN-002). Mismo patrón que
// `OrganizationSidebarModuleBackfillTest`: RefreshDatabase la corre antes de
// que existan datos, así que el escenario real (datos previos) se prueba
// invocando `up()` de nuevo.

function runTaxIdNormalization(): void
{
    $migration = require base_path('database/migrations/2026_11_03_000002_normalize_organizations_tax_id.php');
    $migration->up();
}

test('normaliza las identificaciones existentes según su tipo, sin validar el dígito de verificación guardado', function () {
    $withWrongCheckDigit = Organization::factory()->create(['tax_id' => '900123456-1', 'tax_id_type' => 'NIT']);
    $withDots = Organization::factory()->create(['tax_id' => '901.111.111', 'tax_id_type' => 'NIT']);
    $cedula = Organization::factory()->create(['tax_id' => '1.127.607.127', 'tax_id_type' => 'CC']);
    $passport = Organization::factory()->create(['tax_id' => 'ab 123', 'tax_id_type' => 'Pasaporte']);

    runTaxIdNormalization();

    expect($withWrongCheckDigit->fresh()->tax_id)->toBe('900123456')
        ->and($withDots->fresh()->tax_id)->toBe('901111111')
        ->and($cedula->fresh()->tax_id)->toBe('1127607127')
        ->and($passport->fresh()->tax_id)->toBe('AB123');
});

test('si dos organizaciones activas del mismo tipo chocan, se detiene sin cambiar nada y las lista', function () {
    $first = Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT', 'legal_name' => 'Primera S.A.S.']);
    $second = Organization::factory()->create(['tax_id' => '900.111.222-1', 'tax_id_type' => 'NIT', 'legal_name' => 'Segunda S.A.S.']);
    $other = Organization::factory()->create(['tax_id' => '901.222.333', 'tax_id_type' => 'NIT']);

    // Hallazgo E (especialista-seguridad, 2026-11-03): el mensaje queda en
    // los logs de despliegue, así que lleva solo ids, sin razón social ni
    // identificación (en una CC son datos personales, Ley 1581).
    expect(fn () => runTaxIdNormalization())->toThrow(RuntimeException::class, "#{$second->id} choca con #{$first->id}");
    try {
        runTaxIdNormalization();
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('Segunda S.A.S.')->not->toContain('900.111.222');
    }

    expect($second->fresh()->tax_id)->toBe('900.111.222-1')
        ->and($other->fresh()->tax_id)->toBe('901.222.333')
        ->and($first->fresh()->tax_id)->toBe('900111222');
});

test('si un valor no se puede normalizar, se detiene sin cambiar nada y lo lista', function () {
    $invalid = Organization::factory()->create(['tax_id' => 'CC-ABC', 'tax_id_type' => 'CC', 'legal_name' => 'Cédula Rara']);
    $other = Organization::factory()->create(['tax_id' => '901.222.333', 'tax_id_type' => 'NIT']);

    expect(fn () => runTaxIdNormalization())->toThrow(RuntimeException::class, "#{$invalid->id}");

    expect($invalid->fresh()->tax_id)->toBe('CC-ABC')
        ->and($other->fresh()->tax_id)->toBe('901.222.333');
});

test('la organización Plataforma queda intacta', function () {
    // `is_platform_tenant` no es asignable en masa y solo puede haber una
    // (índice único parcial): se reutiliza si ya existe.
    $platform = Organization::query()->where('is_platform_tenant', true)->first() ?? Organization::factory()->create();
    $platform->forceFill(['tax_id' => PlatformOrganizationSeeder::PLATFORM_TAX_ID, 'tax_id_type' => 'NIT', 'is_platform_tenant' => true])->save();

    runTaxIdNormalization();

    expect($platform->fresh()->tax_id)->toBe(PlatformOrganizationSeeder::PLATFORM_TAX_ID);
});

test('las eliminadas se normalizan si se puede, pero no cuentan para los choques', function () {
    $active = Organization::factory()->create(['tax_id' => '900111222', 'tax_id_type' => 'NIT']);
    $deleted = Organization::factory()->create(['tax_id' => '900.111.222', 'tax_id_type' => 'NIT']);
    $deleted->delete();
    $deletedInvalid = Organization::factory()->create(['tax_id' => 'CC-ABC', 'tax_id_type' => 'CC']);
    $deletedInvalid->delete();

    runTaxIdNormalization();

    expect($active->fresh()->tax_id)->toBe('900111222')
        ->and(Organization::withTrashed()->find($deleted->id)->tax_id)->toBe('900111222')
        ->and(Organization::withTrashed()->find($deletedInvalid->id)->tax_id)->toBe('CC-ABC');
});

// Hallazgo G (especialista-seguridad, 2026-11-03): un tipo fuera del catálogo
// pasaba sin normalizar ni reportarse.
test('un tipo de identificación fuera del catálogo detiene la migración', function () {
    $unknown = Organization::factory()->create(['tax_id' => '123', 'tax_id_type' => 'RUT']);

    expect(fn () => runTaxIdNormalization())->toThrow(RuntimeException::class, "#{$unknown->id}");
});
