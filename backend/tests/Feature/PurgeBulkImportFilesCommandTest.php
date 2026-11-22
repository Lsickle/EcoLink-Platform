<?php

use App\Jobs\ProcessGeneratorBulkImportJob;
use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\UserStatus;
use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GeneratorBulkImportFixtures as Fx;

// Spec 001 (T037, US4, FR-018, SC-005, research R3, R10.8): limpieza diaria
// de los archivos de la carga masiva. Prefijo `pbif`.

beforeEach(function () {
    // Los temporales (R10.8) van bajo storage_path(): en los tests, a un
    // directorio propio para no tocar el storage real (la suite corre como
    // root y el worker como sail).
    $this->app->useStoragePath(sys_get_temp_dir().'/pbif-storage-'.getmypid());
    File::deleteDirectory(storage_path('app/private/tmp-bulk'));
    UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    Storage::fake(config('filesystems.bulk_imports_disk'));
});

afterEach(function () {
    File::deleteDirectory(storage_path('app/private/tmp-bulk'));
});

function pbifDisk(): Illuminate\Contracts\Filesystem\Filesystem
{
    return Storage::disk(config('filesystems.bulk_imports_disk'));
}

/** Carga con su archivo en el disco, creada hace `$daysAgo` días. */
function pbifImport(int $daysAgo, string $state = 'completed', array $attributes = []): GeneratorBulkImport
{
    $path = Str::uuid().'.xlsx';
    pbifDisk()->put($path, 'contenido');

    $import = GeneratorBulkImport::factory()->{$state}()->create([
        'storage_disk' => config('filesystems.bulk_imports_disk'),
        'stored_path' => $path,
        ...$attributes,
    ]);
    $import->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $import->fresh();
}

/** Fija la fecha de modificación de un archivo del disco falso. */
function pbifAge(string $path, int $days): void
{
    touch(pbifDisk()->path($path), now()->subDays($days)->getTimestamp());
}

test('spec 001 T037 FR-018 una carga de hace 31 días pierde su archivo y conserva la carga, sus ítems y el resultado', function () {
    $acting = Organization::factory()->create();
    $owner = Fx::actor([], $acting->id);
    $import = pbifImport(31, 'completed', [
        'acting_organization_id' => $acting->id,
        'tenant_organization_id' => $acting->id,
        'created_by' => $owner->id,
    ]);
    $path = $import->stored_path;
    GeneratorBulkImportItem::factory()->error()->count(2)->sequence(['group_index' => 0], ['group_index' => 1])->create(['generator_bulk_import_id' => $import->id]);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    $import->refresh();
    expect(pbifDisk()->exists($path))->toBeFalse()
        ->and($import->stored_path)->toBeNull()
        ->and($import->file_purged_at)->not->toBeNull()
        ->and($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(2);

    $this->actingAs($owner)->getJson("/api/admin/generators/bulk-imports/{$import->uuid}")
        ->assertOk()
        ->assertJsonPath('data.file_available', false);
});

test('spec 001 T037 FR-018 una carga de hace 29 días conserva su archivo', function () {
    $import = pbifImport(29);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    $import->refresh();
    expect(pbifDisk()->exists($import->stored_path))->toBeTrue()
        ->and($import->file_purged_at)->toBeNull();
});

test('spec 001 T037 decisión técnica una carga QUEUED o PROCESSING de más de 30 días no pierde su archivo', function (string $state) {
    $import = pbifImport(40, $state);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    $import->refresh();
    expect(pbifDisk()->exists($import->stored_path))->toBeTrue()
        ->and($import->file_purged_at)->toBeNull();
})->with(['queued', 'processing']);

test('spec 001 T037 SC-005 un archivo del disco de más de 31 días sin carga asociada se borra', function () {
    $oldOrphan = '6f1c2b9e-0000-4000-8000-00000000aa01.xlsx';
    $recentOrphan = '6f1c2b9e-0000-4000-8000-00000000aa02.xlsx';
    pbifDisk()->put($oldOrphan, 'x');
    pbifAge($oldOrphan, 32);
    pbifDisk()->put($recentOrphan, 'x');
    pbifAge($recentOrphan, 5);
    // Archivo viejo pero referenciado por una carga viva: no es huérfano.
    $live = pbifImport(2, 'processing');
    pbifAge($live->stored_path, 40);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect(pbifDisk()->exists($oldOrphan))->toBeFalse()
        ->and(pbifDisk()->exists($recentOrphan))->toBeTrue()
        ->and(pbifDisk()->exists($live->stored_path))->toBeTrue();
});

// Defensa ante un bucket compartido: el barrido solo toca archivos con el
// nombre que genera la carga ({uuid}.xlsx); nada más del disco es "huérfano".
test('spec 001 T037 R10.8 el barrido de huérfanos ignora archivos que no tienen el nombre de una carga', function () {
    foreach (['otro-modulo/manifiesto.pdf', 'reporte.xlsx', 'no-uuid-1234.xlsx'] as $path) {
        pbifDisk()->put($path, 'x');
        pbifAge($path, 90);
    }

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect(pbifDisk()->exists('otro-modulo/manifiesto.pdf'))->toBeTrue()
        ->and(pbifDisk()->exists('reporte.xlsx'))->toBeTrue()
        ->and(pbifDisk()->exists('no-uuid-1234.xlsx'))->toBeTrue();
});

test('spec 001 R10.8 en S3 el disco bulk_imports usa un prefijo propio dentro del bucket', function () {
    putenv('BULK_IMPORT_DISK=s3');
    try {
        $s3 = (require base_path('config/filesystems.php'))['disks']['bulk_imports'];
    } finally {
        putenv('BULK_IMPORT_DISK');
    }

    expect($s3['driver'])->toBe('s3')
        ->and($s3['root'] ?? null)->toBe('bulk-imports');
});

test('spec 001 T037 R10.8 un temporal de tmp-bulk de más de 1 día se borra', function () {
    $old = ProcessGeneratorBulkImportJob::temporaryPath((string) Str::uuid());
    $recent = ProcessGeneratorBulkImportJob::temporaryPath((string) Str::uuid());
    File::ensureDirectoryExists(dirname($old));
    File::put($old, 'x');
    touch($old, now()->subDays(2)->getTimestamp());
    File::put($recent, 'x');

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect(File::exists($old))->toBeFalse()
        ->and(File::exists($recent))->toBeTrue();
});

test('spec 001 T037 correr el comando dos veces no da error y no vuelve a tocar la carga', function () {
    $import = pbifImport(31);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);
    $purgedAt = $import->fresh()->file_purged_at;

    $this->travel(1)->days();
    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect($import->fresh()->file_purged_at->equalTo($purgedAt))->toBeTrue();
});

test('spec 001 T037 imprime un resumen con los conteos', function () {
    pbifImport(31);
    pbifDisk()->put('6f1c2b9e-0000-4000-8000-00000000aa03.xlsx', 'x');
    pbifAge('6f1c2b9e-0000-4000-8000-00000000aa03.xlsx', 32);

    $this->artisan('bulk-imports:purge-files')
        ->expectsOutputToContain('Archivos de cargas borrados: 1')
        ->expectsOutputToContain('Archivos huérfanos borrados: 1')
        ->expectsOutputToContain('Temporales borrados: 0')
        ->assertExitCode(0);
});

// ---- Spec 018 (T022, US4, FR-012, research R6): cargas de Residuos ----

/** Carga de Residuos con su archivo en el disco, creada hace `$daysAgo` días. */
function pbifWasteImport(int $daysAgo, string $state = 'completed'): WasteBulkImport
{
    $path = Str::uuid().'.xlsx';
    pbifDisk()->put($path, 'contenido');

    $import = WasteBulkImport::factory()->{$state}()->create([
        'storage_disk' => config('filesystems.bulk_imports_disk'),
        'stored_path' => $path,
    ]);
    $import->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $import->fresh();
}

test('spec 018 T022 FR-012 una carga de Residuos de hace 31 días pierde su archivo y conserva la carga y sus ítems', function () {
    $import = pbifWasteImport(31);
    WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id]);
    $path = $import->stored_path;

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    $import->refresh();
    expect(pbifDisk()->exists($path))->toBeFalse()
        ->and($import->stored_path)->toBeNull()
        ->and($import->file_purged_at)->not->toBeNull()
        ->and($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->items()->count())->toBe(1);
});

test('spec 018 T022 una carga de Residuos de hace 29 días, o en cola o en proceso, conserva su archivo', function (int $days, string $state) {
    $import = pbifWasteImport($days, $state);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect(pbifDisk()->exists($import->stored_path))->toBeTrue()
        ->and($import->fresh()->file_purged_at)->toBeNull();
})->with([
    'reciente' => [29, 'completed'],
    'en cola de 40 días' => [40, 'queued'],
    'en proceso de 40 días' => [40, 'processing'],
]);

test('spec 018 T022 R6 el archivo de una carga de Residuos viva de más de 31 días no se borra como huérfano', function () {
    $live = pbifWasteImport(40, 'processing');
    pbifAge($live->stored_path, 40);
    $orphan = '6f1c2b9e-0000-4000-8000-00000000bb01.xlsx';
    pbifDisk()->put($orphan, 'x');
    pbifAge($orphan, 40);

    $this->artisan('bulk-imports:purge-files')->assertExitCode(0);

    expect(pbifDisk()->exists($live->stored_path))->toBeTrue()
        ->and(pbifDisk()->exists($orphan))->toBeFalse();
});

test('spec 018 T022 el resumen cuenta las cargas de Generadores y de Residuos', function () {
    pbifImport(31);
    pbifWasteImport(31);

    $this->artisan('bulk-imports:purge-files')
        ->expectsOutputToContain('Archivos de cargas borrados: 2')
        ->assertExitCode(0);
});
