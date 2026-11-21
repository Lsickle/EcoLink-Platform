<?php

use App\Providers\AppServiceProvider;

// Spec 001 (research R3, R10.8, T005): disco `bulk_imports` para el Excel de
// la carga masiva. Privado y sin servir por URL; en producción, s3.

test('spec 001 R10.8 el disco bulk_imports es local privado bajo storage/app/private/bulk-imports y no se sirve', function () {
    $disk = config('filesystems.disks.'.config('filesystems.bulk_imports_disk'));

    expect(config('filesystems.bulk_imports_disk'))->toBe('bulk_imports')
        ->and($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/private/bulk-imports'))
        ->and($disk['serve'])->toBeFalse()
        ->and($disk['visibility'])->toBe('private');
});

test('spec 001 R3 en producción la app no arranca si BULK_IMPORT_DISK no es s3', function () {
    expect(fn () => AppServiceProvider::assertBulkImportDiskIsSafe(true))->toThrow(RuntimeException::class, 'BULK_IMPORT_DISK');

    AppServiceProvider::assertBulkImportDiskIsSafe(false);

    config(['filesystems.disks.bulk_imports.driver' => 's3']);
    AppServiceProvider::assertBulkImportDiskIsSafe(true);
});

test('spec 001 R10.8 H9 en producción con s3 la app no arranca si el prefijo (root) del disco está vacío', function (?string $root) {
    config(['filesystems.disks.bulk_imports.driver' => 's3', 'filesystems.disks.bulk_imports.root' => $root]);

    expect(fn () => AppServiceProvider::assertBulkImportDiskIsSafe(true))->toThrow(RuntimeException::class, 'BULK_IMPORT_PREFIX');

    // Fuera de producción no se exige.
    AppServiceProvider::assertBulkImportDiskIsSafe(false);

    config(['filesystems.disks.bulk_imports.root' => 'bulk-imports']);
    AppServiceProvider::assertBulkImportDiskIsSafe(true);
})->with(['null' => null, 'vacío' => '', 'solo espacios y barras' => ' / ']);
