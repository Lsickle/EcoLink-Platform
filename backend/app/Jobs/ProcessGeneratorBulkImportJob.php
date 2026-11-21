<?php

namespace App\Jobs;

use App\Models\GeneratorBulkImport;
use App\Models\Organization;
use App\Models\User;
use App\Services\GeneratorBulkImportService;
use App\Services\SecurityEventLogger;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Spec 001 (FR-003 a FR-005, FR-007, FR-027, aclaración 1; research R1, R6,
 * R10.6 a R10.9): procesa una carga masiva de Generadores por bloques de hasta
 * `BLOCK_SIZE` grupos (unos 25 s, por debajo del `retry_after` de 90 s). Cada
 * bloque vuelve a leer y agrupar el archivo (determinista) y sigue desde
 * `next_group_index`; al terminar despacha el siguiente o cierra la carga.
 * Mismo patrón que `SuggestBranchLocationsJob` (spec 012b).
 *
 * Sin transacción externa al bloque: cada grupo conserva la suya
 * (`GeneratorBulkImportService::processRange()`).
 */
class ProcessGeneratorBulkImportJob implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'bulk-import';

    public const BLOCK_SIZE = 100;

    /** R10.7 (FR-027): motivo cuando cambió la autorización entre bloques. */
    public const AUTHORIZATION_CHANGED_REASON = 'La autorización de quien ejecutó la carga cambió';

    /** R1: motivo genérico al agotar los reintentos, sin detalles internos. */
    public const FAILURE_REASON = 'No fue posible terminar la carga.';

    /** Tamaño del bloque; los tests lo bajan para no crear cientos de Generadores. */
    public static int $blockSize = self::BLOCK_SIZE;

    /** Ventana de reintentos de un bloque, desde que se despacha. */
    public const RETRY_WINDOW_MINUTES = 30;

    /**
     * Hallazgo del /code-review (2026-11-21): con `$tries = 3`, cada `release`
     * de `WithoutOverlapping` gastaba un intento, y un bloque muerto por
     * timeout tenía un solo reintento real. Ahora los intentos no tienen tope
     * (`0`, que prevalece sobre el `--tries=3` del worker): el bloque falla al
     * llegar a `$maxExceptions` excepciones (los timeouts del worker también
     * cuentan; los `release` no) o al vencer `retryUntil()`. En ambos casos el
     * worker llama a `failed()`.
     */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 75;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public readonly string $bulkImportUuid)
    {
        $this->onQueue(self::QUEUE);
    }

    /**
     * R10.6: un solo bloque a la vez por carga. `expireAfter` supera el
     * timeout, para que un proceso muerto no deje el candado para siempre; y
     * `releaseAfter(60)` hace que el reintento de un bloque que murió por
     * timeout (reaparece a los 90 s) espere a que el candado venza (120 s).
     * Cada `release` suma un intento, pero no cuenta para `$maxExceptions` y
     * los intentos no tienen tope: solo lo limita `retryUntil()`.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("bulk-import:{$this->bulkImportUuid}"))->releaseAfter(60)->expireAfter(120)];
    }

    /**
     * Se evalúa al despachar (va en el payload): cada bloque tiene su propia
     * ventana de `RETRY_WINDOW_MINUTES`.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_WINDOW_MINUTES);
    }

    public function handle(GeneratorBulkImportService $service): void
    {
        $import = GeneratorBulkImport::query()->where('uuid', $this->bulkImportUuid)->first();

        if ($import === null || ! $this->markProcessing($import)) {
            return;
        }

        $import->refresh();
        $parsed = self::withLocalCopy($import, $service->parse(...));

        // FR-027 / R10.7: antes de cada bloque, y antes de escribir nada.
        if (! self::isStillAuthorized($import)) {
            $this->markFailed($import, self::AUTHORIZATION_CHANGED_REASON, $parsed['groups'][$import->next_group_index]['first_row'] ?? null);

            return;
        }

        $service->initialize($import, $parsed);
        $cursor = $service->processRange($import, $parsed['groups'], self::$blockSize, self::auditContext($import));

        if ($cursor < count($parsed['groups'])) {
            // El segundo de espera deja que este bloque suelte el candado de
            // `WithoutOverlapping` antes de que otro worker tome el siguiente.
            self::dispatch($import->uuid)->delay(now()->addSecond());

            return;
        }

        $this->markCompleted($import);
    }

    /**
     * R1: reintentos agotados. La carga queda FAILED con un motivo genérico y
     * la fila donde quedó; lo procesado se conserva. El worker ya reporta la
     * excepción de cada intento.
     */
    public function failed(?Throwable $exception = null): void
    {
        $import = GeneratorBulkImport::query()->where('uuid', $this->bulkImportUuid)->first();

        if ($import === null || $import->isFinal()) {
            return;
        }

        $this->markFailed($import, self::FAILURE_REASON, $this->firstRowAtCursor($import));
    }

    /**
     * Transición condicional (R10.6): una carga en estado final no se toca.
     */
    private function markProcessing(GeneratorBulkImport $import): bool
    {
        return GeneratorBulkImport::query()
            ->whereKey($import->id)
            ->whereIn('status', [GeneratorBulkImport::STATUS_QUEUED, GeneratorBulkImport::STATUS_PROCESSING])
            ->update([
                'status' => GeneratorBulkImport::STATUS_PROCESSING,
                'started_at' => DB::raw('COALESCE(started_at, now())'),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * R10.6: el paso a COMPLETED y su evento van en la misma transacción, y el
     * evento solo sale si este UPDATE fue el que cerró la carga.
     */
    private function markCompleted(GeneratorBulkImport $import): void
    {
        DB::transaction(function () use ($import) {
            $closed = GeneratorBulkImport::query()
                ->whereKey($import->id)
                ->where('status', GeneratorBulkImport::STATUS_PROCESSING)
                ->whereColumn('next_group_index', '>=', 'total_groups')
                ->update(['status' => GeneratorBulkImport::STATUS_COMPLETED, 'finished_at' => now(), 'updated_at' => now()]);

            if ($closed !== 1) {
                return;
            }

            $import->refresh();
            $this->logBatchEvent(
                $import, 'GENERATOR_BULK_IMPORT_EXECUTED', 'SUCCESS',
                "Carga masiva de Generadores ejecutada en nombre de la organización #{$import->acting_organization_id}: {$import->created_count} creados, {$import->linked_existing_count} vinculados a organizaciones existentes, {$import->error_count} errores.",
            );
        });
    }

    private function markFailed(GeneratorBulkImport $import, string $reason, ?int $failedAtRow): void
    {
        DB::transaction(function () use ($import, $reason, $failedAtRow) {
            $failed = GeneratorBulkImport::query()
                ->whereKey($import->id)
                ->whereIn('status', [GeneratorBulkImport::STATUS_QUEUED, GeneratorBulkImport::STATUS_PROCESSING])
                ->update([
                    'status' => GeneratorBulkImport::STATUS_FAILED,
                    'failure_reason' => $reason,
                    'failed_at_row' => $failedAtRow,
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($failed !== 1) {
                return;
            }

            $import->refresh();
            $this->logBatchEvent(
                $import, 'GENERATOR_BULK_IMPORT_FAILED', 'FAILURE',
                "Carga masiva de Generadores en nombre de la organización #{$import->acting_organization_id} no terminó: {$reason}. Procesado hasta entonces: {$import->created_count} creados, {$import->linked_existing_count} vinculados, {$import->error_count} errores.",
                ['failed_at_row' => $failedAtRow, 'failure_reason' => $reason],
            );
        });
    }

    /**
     * FR-007 / R6: totales, huella y nombre del archivo, más la carga.
     *
     * @param  array<string, mixed>  $extra
     */
    private function logBatchEvent(GeneratorBulkImport $import, string $event, string $result, string $description, array $extra = []): void
    {
        $context = self::auditContext($import);

        SecurityEventLogger::log($context, $event, $result, $description, User::query()->find($import->created_by), [
            'on_behalf_of_organization_id' => $import->acting_organization_id,
            'created' => $import->created_count,
            'linked_existing' => $import->linked_existing_count,
            'errors_count' => $import->error_count,
            'file_sha256' => $import->file_sha256,
            'file_name' => $import->original_filename,
            ...$extra,
            ...$context['metadata'],
        ]);
    }

    /**
     * R6 / R10.9: en la cola no hay petición; la auditoría usa la IP y el user
     * agent guardados al subir el archivo.
     *
     * @return array{ip: string|null, user_agent: string|null, metadata: array{bulk_import_id: string, origin: string, requested_at: string|null}}
     */
    public static function auditContext(GeneratorBulkImport $import): array
    {
        return [
            'ip' => $import->request_ip,
            'user_agent' => $import->request_user_agent,
            'metadata' => [
                'bulk_import_id' => $import->uuid,
                'origin' => 'QUEUE',
                'requested_at' => $import->created_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * FR-027 / R10.7: el actor sigue utilizable (mismo criterio que
     * `EnsureUserIsActive`), la organización actora sigue activa, el actor
     * sigue siendo de ella (o es staff de EcoLink, H5), y ambos
     * conservan la capacidad y el permiso del vínculo de la carga (mismo
     * criterio que `GeneratorBulkImportController::store()`).
     */
    public static function isStillAuthorized(GeneratorBulkImport $import): bool
    {
        $actor = User::query()->with('status')->find($import->created_by);
        $organization = Organization::query()->find($import->acting_organization_id);

        if ($actor === null || $actor->locked_until !== null || $actor->status?->code !== 'ACTIVE') {
            return false;
        }

        if ($organization === null || ! $organization->is_active) {
            return false;
        }

        // Revisión de seguridad H5: el actor sigue siendo de la organización
        // actora, o es staff de EcoLink (único que carga en nombre de otra).
        if (! $actor->isPlatformStaff() && $actor->tenant_organization_id !== $import->acting_organization_id) {
            return false;
        }

        return match ($import->link_as) {
            'gestor' => $organization->hasCapability('can_treat_waste') && $actor->hasPermission('generator_gestor_relationships.create'),
            'subgestor' => $organization->hasCapability('can_transport_waste') && $actor->hasPermission('generator_subgestor_relationships.create'),
            default => false,
        };
    }

    /**
     * R10.8: PhpSpreadsheet necesita una ruta local. La copia va a
     * `storage/app/private/tmp-bulk/{uuid}.xlsx` (se sobrescribe en cada
     * reintento) y se borra apenas termina de leerse, falle o no.
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    public static function withLocalCopy(GeneratorBulkImport $import, callable $callback): mixed
    {
        if ($import->stored_path === null) {
            throw new RuntimeException("La carga {$import->uuid} ya no tiene su archivo.");
        }

        $path = self::temporaryPath($import->uuid);
        File::ensureDirectoryExists(dirname($path));

        try {
            $source = Storage::disk($import->storage_disk)->readStream($import->stored_path);
            $target = fopen($path, 'wb');
            stream_copy_to_stream($source, $target);
            fclose($target);
            if (is_resource($source)) {
                fclose($source);
            }

            return $callback($path);
        } finally {
            File::delete($path);
        }
    }

    public static function temporaryPath(string $uuid): string
    {
        return self::temporaryDirectory()."/{$uuid}.xlsx";
    }

    /** R10.8: directorio de las copias temporales (lo limpia `bulk-imports:purge-files`). */
    public static function temporaryDirectory(): string
    {
        return storage_path('app/private/tmp-bulk');
    }

    private function firstRowAtCursor(GeneratorBulkImport $import): ?int
    {
        try {
            $groups = self::withLocalCopy($import, fn (string $path) => app(GeneratorBulkImportService::class)->parse($path)['groups']);
        } catch (Throwable) {
            return null;
        }

        return $groups[$import->next_group_index]['first_row'] ?? null;
    }
}
