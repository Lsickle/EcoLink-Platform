<?php

namespace App\Jobs;

use App\Exceptions\BulkImportNoLongerProcessing;
use App\Jobs\Concerns\ProcessesBulkImportFile;
use App\Models\Organization;
use App\Models\User;
use App\Models\WasteBulkImport;
use App\Services\SecurityEventLogger;
use App\Services\WasteBulkImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 018 (FR-003 a FR-009, SC-003, research R1, R3, R5): procesa una carga
 * masiva de Residuos por bloques de hasta `BLOCK_SIZE` filas válidas (unos
 * 7 s en producción, muy por debajo del timeout de 75 s). Cada bloque vuelve
 * a leer el archivo con `parse()` (determinista) y sigue desde
 * `next_row_index`; al terminar despacha el siguiente o cierra la carga.
 * Mismo patrón que `ProcessGeneratorBulkImportJob` (spec 001), con quien
 * comparte `ProcessesBulkImportFile` (T004).
 *
 * Sin transacción externa al bloque: cada fila conserva la suya
 * (`WasteBulkImportService::processRange()`), y el cursor avanza dentro de
 * ella. Un residuo no tiene clave natural: es lo único que evita crearlo dos
 * veces al reintentar (FR-005).
 */
class ProcessWasteBulkImportJob implements ShouldQueue
{
    use ProcessesBulkImportFile, Queueable;

    public const QUEUE = 'bulk-import';

    public const BLOCK_SIZE = 200;

    /** FR-009 / R3: motivo cuando cambió la autorización entre bloques (el mismo de la spec 001). */
    public const AUTHORIZATION_CHANGED_REASON = ProcessGeneratorBulkImportJob::AUTHORIZATION_CHANGED_REASON;

    /** FR-005: motivo genérico al agotar los reintentos, sin detalles internos. */
    public const FAILURE_REASON = ProcessGeneratorBulkImportJob::FAILURE_REASON;

    /** Tamaño del bloque; los tests lo bajan para no crear cientos de residuos. */
    public static int $blockSize = self::BLOCK_SIZE;

    /**
     * Mismo criterio que la spec 001 (hallazgo del /code-review del
     * 2026-11-21): sin tope de intentos (`0`, prevalece sobre el `--tries=3`
     * del worker), así los `release` de `WithoutOverlapping` no la hacen
     * fallar. Falla al llegar a `$maxExceptions` o al vencer `retryUntil()`,
     * y en ambos casos el worker llama a `failed()`.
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

    public function handle(WasteBulkImportService $service): void
    {
        $import = WasteBulkImport::query()->where('uuid', $this->bulkImportUuid)->first();

        if ($import === null || ! $this->markProcessing($import)) {
            return;
        }

        $import->refresh();
        $parsed = self::withLocalCopy($import, $service->parse(...));

        // Hallazgo de la revisión de código (2026-11-21): los totales y los
        // errores de parseo se fijan antes de revisar la autorización
        // (condicional e idempotente), así una carga que falla en el primer
        // bloque muestra igual sus filas.
        $service->initialize($import, $parsed);

        // FR-009 / R3: antes de cada bloque, y antes de crear nada. B6: la
        // auditoría guarda qué condición falló; el motivo visible es genérico.
        $authorizationFailure = self::authorizationFailure($import);

        if ($authorizationFailure !== null) {
            $this->markFailed(
                $import, self::AUTHORIZATION_CHANGED_REASON, $parsed['rows'][$import->next_row_index]['row'] ?? null,
                ['authorization_failure' => $authorizationFailure],
            );

            return;
        }

        try {
            $cursor = $service->processRange($import, $parsed['rows'], self::$blockSize, self::auditContext($import));
        } catch (BulkImportNoLongerProcessing) {
            // B1: otro intento cerró la carga a mitad de este bloque; la fila
            // en curso ya se revirtió y no queda nada más que hacer.
            return;
        }

        if ($cursor < count($parsed['rows'])) {
            // El segundo de espera deja que este bloque suelte el candado de
            // `WithoutOverlapping` antes de que otro worker tome el siguiente.
            self::dispatch($import->uuid)->delay(now()->addSecond());

            return;
        }

        $this->markCompleted($import);
    }

    /**
     * FR-005: reintentos agotados. La carga queda FAILED con un motivo
     * genérico y la fila donde quedó; lo creado se conserva. El worker ya
     * reporta la excepción de cada intento.
     */
    public function failed(?Throwable $exception = null): void
    {
        $import = WasteBulkImport::query()->where('uuid', $this->bulkImportUuid)->first();

        if ($import === null || $import->isFinal()) {
            return;
        }

        $this->markFailed($import, self::FAILURE_REASON, $this->rowAtCursor($import));
    }

    /**
     * Transición condicional: una carga en estado final no se toca.
     */
    private function markProcessing(WasteBulkImport $import): bool
    {
        return WasteBulkImport::query()
            ->whereKey($import->id)
            ->whereIn('status', [WasteBulkImport::STATUS_QUEUED, WasteBulkImport::STATUS_PROCESSING])
            ->update([
                'status' => WasteBulkImport::STATUS_PROCESSING,
                // Mismo reloj que finished_at (PHP), no el de la base (T028 spec 018).
                'started_at' => DB::raw('COALESCE(started_at, '.DB::getPdo()->quote(now()->toDateTimeString('microsecond')).')'),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * El paso a COMPLETED y su evento van en la misma transacción, y el
     * evento solo sale si este UPDATE fue el que cerró la carga (FR-007: un
     * solo `WASTE_BULK_IMPORT_EXECUTED`).
     */
    private function markCompleted(WasteBulkImport $import): void
    {
        DB::transaction(function () use ($import) {
            $closed = WasteBulkImport::query()
                ->whereKey($import->id)
                ->where('status', WasteBulkImport::STATUS_PROCESSING)
                ->whereColumn('next_row_index', '>=', 'total_valid_rows')
                ->update(['status' => WasteBulkImport::STATUS_COMPLETED, 'finished_at' => now(), 'updated_at' => now()]);

            if ($closed !== 1) {
                return;
            }

            $import->refresh();
            // Mismo texto que emitía `WasteBulkImportController::store()`.
            $this->logBatchEvent(
                $import, 'WASTE_BULK_IMPORT_EXECUTED', 'SUCCESS',
                "Carga masiva de Residuos ejecutada en nombre de la organización #{$import->acting_organization_id}: {$import->created_count} creados, {$import->error_count} errores.",
            );
        });
    }

    /**
     * @param  array<string, mixed>  $extra  metadata adicional del evento (B6: `authorization_failure`)
     */
    private function markFailed(WasteBulkImport $import, string $reason, ?int $failedAtRow, array $extra = []): void
    {
        DB::transaction(function () use ($import, $reason, $failedAtRow, $extra) {
            $failed = WasteBulkImport::query()
                ->whereKey($import->id)
                ->whereIn('status', [WasteBulkImport::STATUS_QUEUED, WasteBulkImport::STATUS_PROCESSING])
                ->update([
                    'status' => WasteBulkImport::STATUS_FAILED,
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
                $import, 'WASTE_BULK_IMPORT_FAILED', 'FAILURE',
                "Carga masiva de Residuos en nombre de la organización #{$import->acting_organization_id} no terminó: {$reason}. Procesado hasta entonces: {$import->created_count} creados, {$import->error_count} errores.",
                ['failed_at_row' => $failedAtRow, 'failure_reason' => $reason, ...$extra],
            );
        });
    }

    /**
     * FR-007: la metadata de hoy (totales, huella y nombre del archivo), más
     * la carga.
     *
     * @param  array<string, mixed>  $extra
     */
    private function logBatchEvent(WasteBulkImport $import, string $event, string $result, string $description, array $extra = []): void
    {
        $context = self::auditContext($import);

        SecurityEventLogger::log($context, $event, $result, $description, User::query()->find($import->created_by), [
            'on_behalf_of_organization_id' => $import->acting_organization_id,
            'created' => $import->created_count,
            'errors_count' => $import->error_count,
            'file_sha256' => $import->file_sha256,
            'file_name' => $import->original_filename,
            ...$extra,
            ...$context['metadata'],
        ]);
    }

    /**
     * R5: en la cola no hay petición; la auditoría usa la IP y el user agent
     * guardados al subir el archivo.
     *
     * @return array{ip: string|null, user_agent: string|null, metadata: array{bulk_import_id: string, origin: string, requested_at: string|null}}
     */
    public static function auditContext(WasteBulkImport $import): array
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
     * FR-009 / R3 (T016): antes de cada bloque, quien subió la carga todavía
     * puede declarar residuos para esa organización.
     */
    public static function isStillAuthorized(WasteBulkImport $import): bool
    {
        return self::authorizationFailure($import) === null;
    }

    /**
     * FR-009 / R3 (T016), aclaración 2 y B6: la primera condición que falla,
     * o `null` si la carga sigue autorizada. El código va a la auditoría del
     * `WASTE_BULK_IMPORT_FAILED`; el usuario ve el motivo genérico.
     *
     * 1. `actor_inactive`: el actor ya no existe o no es utilizable (mismo
     *    criterio que `EnsureUserIsActive` y que la spec 001: ACTIVE y sin
     *    bloqueo).
     * 2. `permission_revoked`: perdió `wastes.create` (`WastePolicy::create()`).
     *    El staff solo necesita esto y seguir siendo staff.
     * 3. `tenant_changed`: su tenant ya no es el `uploader_organization_id`
     *    guardado (o dejó de ser staff).
     * 4. `uploader_organization_inactive`: su organización se inactivó
     *    (aclaración 2, decisión del usuario, 2026-11-21).
     * 5. `acting_organization_inactive`: la organización destino ya no existe
     *    o se inactivó.
     * 6. `relationship_revoked`: la carga es a nombre de otra organización y
     *    la relación comercial activa con ella se perdió (mismo criterio que
     *    `WasteBulkImportController::resolveActingOrganization()`).
     */
    public static function authorizationFailure(WasteBulkImport $import): ?string
    {
        $actor = User::query()->with(['status', 'tenantOrganization'])->find($import->created_by);

        if ($actor === null || $actor->locked_until !== null || $actor->status?->code !== 'ACTIVE') {
            return 'actor_inactive';
        }

        if (! $actor->hasPermission('wastes.create')) {
            return 'permission_revoked';
        }

        $isStaff = $actor->isPlatformStaff();

        if (! $isStaff) {
            if ($import->uploader_organization_id === null || $actor->tenant_organization_id !== $import->uploader_organization_id) {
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

        if ($isStaff
            || $import->acting_organization_id === $import->uploader_organization_id
            || $actor->hasActiveGeneratorRelationshipWith($import->acting_organization_id)) {
            return null;
        }

        return 'relationship_revoked';
    }

    private function rowAtCursor(WasteBulkImport $import): ?int
    {
        try {
            $rows = self::withLocalCopy($import, fn (string $path) => app(WasteBulkImportService::class)->parse($path)['rows']);
        } catch (Throwable) {
            return null;
        }

        return $rows[$import->next_row_index]['row'] ?? null;
    }
}
