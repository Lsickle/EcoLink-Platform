<?php

namespace App\Jobs;

use App\Exceptions\BulkImportNoLongerProcessing;
use App\Jobs\Concerns\ProcessesBulkImportFile;
use App\Models\GeneratorBulkImport;
use App\Models\Organization;
use App\Models\User;
use App\Services\GeneratorBulkImportService;
use App\Services\SecurityEventLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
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
 *
 * Spec 018 (T004): la copia temporal, sus rutas, `retryUntil()` y el candado
 * por carga viven en `ProcessesBulkImportFile`, compartido con
 * `ProcessWasteBulkImportJob`.
 */
class ProcessGeneratorBulkImportJob implements ShouldQueue
{
    use ProcessesBulkImportFile, Queueable;

    public const QUEUE = 'bulk-import';

    public const BLOCK_SIZE = 100;

    /** R10.7 (FR-027): motivo cuando cambió la autorización entre bloques. */
    public const AUTHORIZATION_CHANGED_REASON = 'La autorización de quien ejecutó la carga cambió';

    /** R1: motivo genérico al agotar los reintentos, sin detalles internos. */
    public const FAILURE_REASON = 'No fue posible terminar la carga.';

    /** Tamaño del bloque; los tests lo bajan para no crear cientos de Generadores. */
    public static int $blockSize = self::BLOCK_SIZE;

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

    public function handle(GeneratorBulkImportService $service): void
    {
        $import = GeneratorBulkImport::query()->where('uuid', $this->bulkImportUuid)->first();

        if ($import === null || ! $this->markProcessing($import)) {
            return;
        }

        $import->refresh();
        $parsed = self::withLocalCopy($import, $service->parse(...));

        // Hallazgo de la revisión de código de la spec 018 (2026-11-21): los
        // totales y los errores de parseo se fijan antes de revisar la
        // autorización (condicional e idempotente), así una carga que falla
        // en el primer bloque muestra igual sus filas.
        $service->initialize($import, $parsed);

        // FR-027 / R10.7: antes de cada bloque, y antes de crear nada. B6: la
        // auditoría guarda qué condición falló; el motivo visible es genérico.
        $authorizationFailure = self::authorizationFailure($import);

        if ($authorizationFailure !== null) {
            $this->markFailed(
                $import, self::AUTHORIZATION_CHANGED_REASON, $parsed['groups'][$import->next_group_index]['first_row'] ?? null,
                ['authorization_failure' => $authorizationFailure],
            );

            return;
        }

        try {
            $cursor = $service->processRange($import, $parsed['groups'], self::$blockSize, self::auditContext($import));
        } catch (BulkImportNoLongerProcessing) {
            // B1: otro intento cerró la carga a mitad de este bloque; el grupo
            // en curso ya se revirtió y no queda nada más que hacer.
            return;
        }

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
                // Mismo reloj que finished_at (PHP), no el de la base (T028 spec 018).
                'started_at' => DB::raw('COALESCE(started_at, '.DB::getPdo()->quote(now()->toDateTimeString('microsecond')).')'),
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

    /**
     * @param  array<string, mixed>  $extra  metadata adicional del evento (B6: `authorization_failure`)
     */
    private function markFailed(GeneratorBulkImport $import, string $reason, ?int $failedAtRow, array $extra = []): void
    {
        DB::transaction(function () use ($import, $reason, $failedAtRow, $extra) {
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
                ['failed_at_row' => $failedAtRow, 'failure_reason' => $reason, ...$extra],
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
     * FR-027 / R10.7: quien subió la carga todavía puede ejecutarla.
     */
    public static function isStillAuthorized(GeneratorBulkImport $import): bool
    {
        return self::authorizationFailure($import) === null;
    }

    /**
     * FR-027 / R10.7, aclaración 9 y B6 (revisión de seguridad de la spec
     * 018): la primera condición que falla, o `null` si la carga sigue
     * autorizada. El código va a la auditoría del
     * `GENERATOR_BULK_IMPORT_FAILED`; el usuario ve el motivo genérico.
     *
     * 1. `actor_inactive`: el actor ya no existe o no es utilizable (mismo
     *    criterio que `EnsureUserIsActive`).
     * 2. `tenant_changed`: el actor ya no es de la organización actora ni
     *    staff de EcoLink (revisión de seguridad H5).
     * 3. `uploader_organization_inactive`: la organización del actor no staff
     *    (que es la actora) se inactivó (aclaración 9, decisión del usuario,
     *    2026-11-21).
     * 4. `acting_organization_inactive`: la organización actora ya no existe
     *    o se inactivó (caso del staff).
     * 5. `permission_revoked`: la organización perdió la capacidad o el actor
     *    el permiso del vínculo de la carga (mismo criterio que
     *    `GeneratorBulkImportController::store()`).
     */
    public static function authorizationFailure(GeneratorBulkImport $import): ?string
    {
        $actor = User::query()->with(['status', 'tenantOrganization'])->find($import->created_by);

        if ($actor === null || $actor->locked_until !== null || $actor->status?->code !== 'ACTIVE') {
            return 'actor_inactive';
        }

        if (! $actor->isPlatformStaff()) {
            if ($actor->tenant_organization_id !== $import->acting_organization_id) {
                return 'tenant_changed';
            }

            if ($actor->tenantOrganization?->is_active !== true) {
                return 'uploader_organization_inactive';
            }
        }

        $organization = Organization::query()->find($import->acting_organization_id);

        if ($organization === null || ! $organization->is_active) {
            return 'acting_organization_inactive';
        }

        $linkStillAllowed = match ($import->link_as) {
            'gestor' => $organization->hasCapability('can_treat_waste') && $actor->hasPermission('generator_gestor_relationships.create'),
            'subgestor' => $organization->hasCapability('can_transport_waste') && $actor->hasPermission('generator_subgestor_relationships.create'),
            default => false,
        };

        return $linkStillAllowed ? null : 'permission_revoked';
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
