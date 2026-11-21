<?php

namespace App\Services;

use App\Jobs\ProcessGeneratorBulkImportJob;
use App\Models\GeneratorBulkImport;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Spec 001 (FR-001, FR-002, research R2, R3, R6, R10.9): deja en cola una
 * carga masiva de Generadores ya autorizada y validada por el controller.
 *
 * Guarda el archivo como `{uuid}.xlsx` en el disco `bulk_imports` (nombre del
 * servidor; el original solo como dato), crea la carga en QUEUED con la IP y
 * el user agent para la auditoría del job, registra
 * `GENERATOR_BULK_IMPORT_QUEUED` en la propia petición y despacha el job
 * DESPUÉS del commit. Si la transacción falla, borra el archivo (mismo
 * criterio que `deleteWritten` de la spec 013).
 *
 * Hallazgo del /code-review (2026-11-21): el despacho va FUERA de la
 * transacción. Antes corría como callback `afterCommit` dentro de
 * `DB::transaction()`, así que un push fallido caía en el mismo `catch` y
 * borraba el archivo de una carga ya confirmada en QUEUED, que quedaba "en
 * cola" para siempre. Ahora, si el push falla, la carga pasa a FAILED con un
 * motivo genérico, se registra `GENERATOR_BULK_IMPORT_FAILED` y se responde
 * 503 (ver `markDispatchFailed()`). El archivo NO se borra en ese caso: lo
 * limpia `bulk-imports:purge-files`, que no excluye FAILED.
 *
 * No llamar dentro de otra transacción: el job se despacharía antes del
 * commit de la carga.
 */
class GeneratorBulkImportStarter
{
    /** Motivo genérico, sin detalles de la cola (R1). */
    public const DISPATCH_FAILED_REASON = 'No se pudo poner la carga en cola. Vuelve a subir el archivo.';

    /**
     * @param  array{ip: string|null, user_agent: string|null}  $requestContext
     */
    public function start(UploadedFile $file, Organization $actingOrganization, User $actor, string $linkAs, array $requestContext): GeneratorBulkImport
    {
        $uuid = (string) Str::uuid();
        $diskName = (string) config('filesystems.bulk_imports_disk');
        $storedPath = "{$uuid}.xlsx";
        $disk = Storage::disk($diskName);

        if ($disk->putFileAs('', $file, $storedPath) === false) {
            throw new RuntimeException('No se pudo guardar el archivo de la carga masiva.');
        }

        try {
            $import = DB::transaction(function () use ($file, $actingOrganization, $actor, $linkAs, $requestContext, $uuid, $diskName, $storedPath) {
                $import = new GeneratorBulkImport([
                    'tenant_organization_id' => $actor->tenant_organization_id,
                    'acting_organization_id' => $actingOrganization->id,
                    'created_by' => $actor->id,
                    'link_as' => $linkAs,
                    // Hallazgo B2 (especialista-seguridad, 2026-11-03): nombre
                    // enviado por el cliente, sin límite de largo.
                    'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_sha256' => hash_file('sha256', $file->getRealPath()),
                    'file_size_bytes' => $file->getSize(),
                    'storage_disk' => $diskName,
                    'stored_path' => $storedPath,
                    'request_ip' => $requestContext['ip'],
                    'request_user_agent' => $requestContext['user_agent'] === null ? null : mb_substr($requestContext['user_agent'], 0, 500),
                ]);
                $import->uuid = $uuid;
                $import->save();

                SecurityEventLogger::log(
                    $requestContext, 'GENERATOR_BULK_IMPORT_QUEUED', 'SUCCESS',
                    "Carga masiva de Generadores recibida en nombre de la organización #{$actingOrganization->id}; queda en cola.",
                    $actor,
                    [
                        'bulk_import_id' => $import->uuid,
                        'on_behalf_of_organization_id' => $actingOrganization->id,
                        'link_as' => $linkAs,
                        'file_sha256' => $import->file_sha256,
                        'file_name' => $import->original_filename,
                    ],
                );

                return $import;
            });
        } catch (Throwable $e) {
            $disk->delete($storedPath);

            throw $e;
        }

        try {
            // `dispatch()` del bus (no `PendingDispatch`): el push ocurre aquí
            // y su excepción se captura aquí, no en un destructor.
            Bus::dispatch(new ProcessGeneratorBulkImportJob($import->uuid));
        } catch (Throwable $e) {
            report($e);
            $this->markDispatchFailed($import, $actor, $requestContext);

            // 503 y no la excepción cruda (500): la carga no se aceptó, el
            // fallo es de infraestructura y transitorio, y el mensaje le dice
            // al usuario qué hacer. La excepción original ya quedó reportada.
            throw new ServiceUnavailableHttpException(null, self::DISPATCH_FAILED_REASON, $e);
        }

        return $import;
    }

    /**
     * Transición condicional (mismo criterio que el job, R10.6): solo una
     * carga todavía QUEUED pasa a FAILED, y el evento sale en la misma
     * transacción y solo si este UPDATE la cerró.
     *
     * @param  array{ip: string|null, user_agent: string|null}  $requestContext
     */
    private function markDispatchFailed(GeneratorBulkImport $import, User $actor, array $requestContext): void
    {
        DB::transaction(function () use ($import, $actor, $requestContext) {
            $failed = GeneratorBulkImport::query()
                ->whereKey($import->id)
                ->where('status', GeneratorBulkImport::STATUS_QUEUED)
                ->update([
                    'status' => GeneratorBulkImport::STATUS_FAILED,
                    'failure_reason' => self::DISPATCH_FAILED_REASON,
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($failed !== 1) {
                return;
            }

            $import->refresh();

            SecurityEventLogger::log(
                $requestContext, 'GENERATOR_BULK_IMPORT_FAILED', 'FAILURE',
                "Carga masiva de Generadores en nombre de la organización #{$import->acting_organization_id} no se pudo poner en cola.",
                $actor,
                [
                    'bulk_import_id' => $import->uuid,
                    'on_behalf_of_organization_id' => $import->acting_organization_id,
                    'link_as' => $import->link_as,
                    'created' => 0,
                    'linked_existing' => 0,
                    'errors_count' => 0,
                    'file_sha256' => $import->file_sha256,
                    'file_name' => $import->original_filename,
                    'failed_at_row' => null,
                    'failure_reason' => self::DISPATCH_FAILED_REASON,
                ],
            );
        });
    }
}
