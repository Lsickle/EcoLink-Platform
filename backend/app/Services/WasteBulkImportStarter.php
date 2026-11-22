<?php

namespace App\Services;

use App\Jobs\ProcessWasteBulkImportJob;
use App\Models\Organization;
use App\Models\User;
use App\Models\WasteBulkImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Spec 018 (FR-002, FR-007, FR-008, FR-013, SC-004, research R2, R5, R6):
 * deja en cola una carga masiva de Residuos ya autorizada y validada por el
 * controller. Copia de `GeneratorBulkImportStarter` (spec 001) con sus
 * lecciones:
 *
 * - guarda el archivo como `{uuid}.xlsx` en el disco privado `bulk_imports`
 *   (el nombre original solo como dato);
 * - crea la carga en QUEUED con la IP y el user agent para la auditoría del
 *   job, y `uploader_organization_id` = tenant del actor (NULL para staff,
 *   R4), y registra `WASTE_BULK_IMPORT_QUEUED` en la propia petición;
 * - despacha el job FUERA de la transacción. Si el push falla, la carga pasa
 *   a FAILED con un motivo genérico, se registra `WASTE_BULK_IMPORT_FAILED` y
 *   se responde 503; el archivo se conserva (lo limpia
 *   `bulk-imports:purge-files`). Si la transacción falla, se borra el archivo.
 *
 * No llamar dentro de otra transacción: el job se despacharía antes del
 * commit de la carga.
 */
class WasteBulkImportStarter
{
    /** Motivo genérico, sin detalles de la cola (el mismo de la spec 001). */
    public const DISPATCH_FAILED_REASON = GeneratorBulkImportStarter::DISPATCH_FAILED_REASON;

    /**
     * @param  array{ip: string|null, user_agent: string|null}  $requestContext
     */
    public function start(UploadedFile $file, Organization $actingOrganization, User $actor, array $requestContext): WasteBulkImport
    {
        $uuid = (string) Str::uuid();
        $diskName = (string) config('filesystems.bulk_imports_disk');
        $storedPath = "{$uuid}.xlsx";
        $disk = Storage::disk($diskName);

        if ($disk->putFileAs('', $file, $storedPath) === false) {
            throw new RuntimeException('No se pudo guardar el archivo de la carga masiva.');
        }

        try {
            $import = DB::transaction(function () use ($file, $actingOrganization, $actor, $requestContext, $uuid, $diskName, $storedPath) {
                $import = new WasteBulkImport([
                    'uploader_organization_id' => $actor->isPlatformStaff() ? null : $actor->tenant_organization_id,
                    'acting_organization_id' => $actingOrganization->id,
                    'created_by' => $actor->id,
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
                    $requestContext, 'WASTE_BULK_IMPORT_QUEUED', 'SUCCESS',
                    "Carga masiva de Residuos recibida en nombre de la organización #{$actingOrganization->id}; queda en cola.",
                    $actor,
                    [
                        'bulk_import_id' => $import->uuid,
                        'on_behalf_of_organization_id' => $actingOrganization->id,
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
            Bus::dispatch(new ProcessWasteBulkImportJob($import->uuid));
        } catch (Throwable $e) {
            report($e);
            $this->markDispatchFailed($import, $actor, $requestContext);

            throw new ServiceUnavailableHttpException(null, self::DISPATCH_FAILED_REASON, $e);
        }

        return $import;
    }

    /**
     * Transición condicional: solo una carga todavía QUEUED pasa a FAILED, y
     * el evento sale en la misma transacción y solo si este UPDATE la cerró.
     *
     * @param  array{ip: string|null, user_agent: string|null}  $requestContext
     */
    private function markDispatchFailed(WasteBulkImport $import, User $actor, array $requestContext): void
    {
        DB::transaction(function () use ($import, $actor, $requestContext) {
            $failed = WasteBulkImport::query()
                ->whereKey($import->id)
                ->where('status', WasteBulkImport::STATUS_QUEUED)
                ->update([
                    'status' => WasteBulkImport::STATUS_FAILED,
                    'failure_reason' => self::DISPATCH_FAILED_REASON,
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($failed !== 1) {
                return;
            }

            $import->refresh();

            SecurityEventLogger::log(
                $requestContext, 'WASTE_BULK_IMPORT_FAILED', 'FAILURE',
                "Carga masiva de Residuos en nombre de la organización #{$import->acting_organization_id} no se pudo poner en cola.",
                $actor,
                [
                    'bulk_import_id' => $import->uuid,
                    'on_behalf_of_organization_id' => $import->acting_organization_id,
                    'created' => 0,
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
