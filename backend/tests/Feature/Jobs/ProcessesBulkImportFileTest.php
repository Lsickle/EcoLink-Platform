<?php

use App\Jobs\Concerns\ProcessesBulkImportFile;
use App\Jobs\ProcessGeneratorBulkImportJob;
use App\Models\WasteBulkImport;
use Illuminate\Support\Facades\Storage;

// Spec 018 (T004, research R1): piezas comunes de los jobs de carga masiva,
// extraídas de `ProcessGeneratorBulkImportJob` sin cambio de comportamiento.
// Prefijo `pbif2`.

beforeEach(function () {
    $this->app->useStoragePath(sys_get_temp_dir().'/pbif2-storage-'.getmypid());
    Storage::fake(config('filesystems.bulk_imports_disk'));
});

test('spec 018 T004 el job de Generadores usa el trait compartido', function () {
    expect(class_uses(ProcessGeneratorBulkImportJob::class))->toContain(ProcessesBulkImportFile::class)
        ->and(ProcessGeneratorBulkImportJob::temporaryDirectory())->toBe(storage_path('app/private/tmp-bulk'));
});

test('spec 018 T004 R10.8 withLocalCopy sirve para cualquier carga: copia a tmp-bulk y borra la copia al terminar', function () {
    $import = WasteBulkImport::factory()->create(['storage_disk' => config('filesystems.bulk_imports_disk')]);
    Storage::disk($import->storage_disk)->put($import->stored_path, 'contenido');
    $host = new class
    {
        use ProcessesBulkImportFile;

        public string $bulkImportUuid = 'x';
    };

    $seen = $host::withLocalCopy($import, fn (string $path) => [$path, file_get_contents($path)]);

    expect($seen)->toBe([storage_path("app/private/tmp-bulk/{$import->uuid}.xlsx"), 'contenido'])
        ->and(file_exists($seen[0]))->toBeFalse();
});
