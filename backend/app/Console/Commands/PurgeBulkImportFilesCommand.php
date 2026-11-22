<?php

namespace App\Console\Commands;

use App\Jobs\ProcessGeneratorBulkImportJob;
use App\Models\GeneratorBulkImport;
use App\Models\WasteBulkImport;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Spec 001 (T038, US4, FR-018, SC-005, research R3, R10.8): limpieza diaria
 * de los archivos de la carga masiva. Idempotente.
 *
 * 1. Cargas con `created_at` de más de 30 días que aún tienen archivo: se
 *    borra el archivo, `stored_path = null` y se fija `file_purged_at`. La
 *    carga y sus ítems se conservan (FR-018).
 * 2. Archivos del disco `bulk_imports` de más de 31 días que ninguna carga
 *    referencia por `stored_path` (huérfanos, SC-005).
 * 3. Copias temporales de `tmp-bulk/` de más de 1 día (R10.8).
 *
 * Decisión técnica (defensiva): una carga en QUEUED o PROCESSING nunca pierde
 * su archivo, aunque tenga más de 30 días; no debería pasar, pero borrarlo
 * rompería una carga viva. Su archivo tampoco cuenta como huérfano.
 */
class PurgeBulkImportFilesCommand extends Command
{
    private const RETENTION_DAYS = 30;

    private const ORPHAN_DAYS = 31;

    private const STORED_NAME_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.xlsx$/';

    private const TEMPORARY_HOURS = 24;

    private const CHUNK_SIZE = 200;

    protected $signature = 'bulk-imports:purge-files';

    protected $description = 'Borra los archivos de las cargas masivas de más de 30 días, los huérfanos del disco y los temporales.';

    public function handle(): int
    {
        $purgedImports = $this->purgeExpiredImportFiles();
        $purgedOrphans = $this->purgeOrphanFiles();
        $purgedTemporaries = $this->purgeTemporaryFiles();

        $this->info("Archivos de cargas borrados: {$purgedImports}");
        $this->info("Archivos huérfanos borrados: {$purgedOrphans}");
        $this->info("Temporales borrados: {$purgedTemporaries}");

        return self::SUCCESS;
    }

    /**
     * Spec 018 (R6): las cargas de Generadores y de Residuos comparten disco
     * y retención; se recorren las dos tablas.
     *
     * @return list<class-string<GeneratorBulkImport|WasteBulkImport>>
     */
    private function importModels(): array
    {
        return [GeneratorBulkImport::class, WasteBulkImport::class];
    }

    private function purgeExpiredImportFiles(): int
    {
        $count = 0;

        foreach ($this->importModels() as $model) {
            $count += $this->purgeExpiredFilesOf($model);
        }

        return $count;
    }

    /**
     * @param  class-string<GeneratorBulkImport|WasteBulkImport>  $model
     */
    private function purgeExpiredFilesOf(string $model): int
    {
        $count = 0;

        $model::query()
            ->whereNotNull('stored_path')
            ->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))
            ->whereNotIn('status', [$model::STATUS_QUEUED, $model::STATUS_PROCESSING])
            ->chunkById(self::CHUNK_SIZE, function (Collection $imports) use (&$count): void {
                foreach ($imports as $import) {
                    Storage::disk($import->storage_disk)->delete($import->stored_path);
                    $import->forceFill(['stored_path' => null, 'file_purged_at' => now()])->save();
                    $count++;
                }
            });

        return $count;
    }

    private function purgeOrphanFiles(): int
    {
        $diskName = config('filesystems.bulk_imports_disk');
        $disk = Storage::disk($diskName);
        $threshold = now()->subDays(self::ORPHAN_DAYS)->getTimestamp();
        $count = 0;

        // Solo los nombres que genera la carga ({uuid}.xlsx en la raíz del
        // disco): si el bucket se comparte, nada ajeno cuenta como huérfano.
        $candidates = array_values(array_filter(
            $disk->files(),
            fn (string $path): bool => preg_match(self::STORED_NAME_PATTERN, $path) === 1,
        ));

        foreach (array_chunk($candidates, self::CHUNK_SIZE) as $paths) {
            // Spec 018 (R6): referenciado por una carga de cualquiera de las
            // dos tablas; si no, el archivo de una carga de Residuos viva se
            // tomaría por huérfano.
            $referenced = collect($this->importModels())
                ->flatMap(fn (string $model) => $model::query()
                    ->where('storage_disk', $diskName)
                    ->whereIn('stored_path', $paths)
                    ->pluck('stored_path'))
                ->unique()
                ->all();

            foreach (array_diff($paths, $referenced) as $path) {
                if ($disk->lastModified($path) < $threshold) {
                    $disk->delete($path);
                    $count++;
                }
            }
        }

        return $count;
    }

    private function purgeTemporaryFiles(): int
    {
        $directory = ProcessGeneratorBulkImportJob::temporaryDirectory();

        if (! File::isDirectory($directory)) {
            return 0;
        }

        $threshold = now()->subHours(self::TEMPORARY_HOURS)->getTimestamp();
        $count = 0;

        foreach (File::files($directory) as $file) {
            if ($file->getMTime() < $threshold && File::delete($file->getPathname())) {
                $count++;
            }
        }

        return $count;
    }
}
