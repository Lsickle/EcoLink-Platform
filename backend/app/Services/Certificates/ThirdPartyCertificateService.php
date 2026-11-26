<?php

namespace App\Services\Certificates;

use App\Exceptions\CodedUnprocessable;
use App\Http\Controllers\Api\Admin\ThirdPartyCertificateController;
use App\Models\ThirdPartyCertificate;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Services\SecurityEventLogger;
use App\Services\StoredFileWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Spec 021 (T039; contracts §8; FR-026, FR-027; research R3; Clarification
 * 4): certificado del tercero (gestor externo, recepción EXTERNAL de la spec
 * 015) que sube la transportadora.
 *
 * En una transacción, con la solicitud bloqueada:
 *   1. la solicitud debe tener residuos en recepciones EXTERNAL de la
 *      transportadora del actor (`unload_receptions.tenant_organization_id`)
 *      cuyo grupo es de ese gestor externo (`gestor_organization_id`, el de
 *      referencia); si no, 422 `NOT_EXTERNAL`;
 *   2. cada una de esas apariciones debe tener línea en una distribución
 *      confirmada no anulada; si no, 422 `NOT_READY`;
 *   3. si ya hay un vigente del par (solicitud, gestor externo), el motivo
 *      es obligatorio (422 `REASON_REQUIRED`, FR-027); el anterior deja de
 *      ser vigente y queda en el historial (`replaces_id`).
 * El PDF se guarda con `StoredFileWriter` (categoría
 * `THIRD_PARTY_CERTIFICATE`, `entity_type` propio que `FileController` no
 * sirve: solo se descarga por {@see ThirdPartyCertificateController}).
 * Si algo falla, se borra el archivo escrito. Quién puede subir lo decide
 * antes `ThirdPartyCertificatePolicy::mayUpload()`.
 *
 * La auditoría (`THIRD_PARTY_CERTIFICATE_UPLOADED`/`_REPLACED`) no lleva el
 * motivo (texto libre, puede traer datos personales).
 */
final class ThirdPartyCertificateService
{
    public const NOT_EXTERNAL = 'NOT_EXTERNAL';

    public const NOT_READY = 'NOT_READY';

    public const REASON_REQUIRED = 'REASON_REQUIRED';

    public const FILE_ENTITY_TYPE = 'THIRD_PARTY_CERTIFICATE';

    public const FILE_CATEGORY = 'THIRD_PARTY_CERTIFICATE';

    /**
     * @param  array{external_gestor_organization_id: int, external_certificate_number: string, external_issued_on: string, external_gestor_name: string, replacement_reason?: ?string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function store(WasteServiceRequest $request, User $actor, array $data, UploadedFile $file, array $context = []): ThirdPartyCertificate
    {
        $stored = null;

        try {
            return DB::transaction(function () use ($request, $actor, $data, $file, $context, &$stored) {
                $locked = WasteServiceRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                $gestorId = (int) $data['external_gestor_organization_id'];
                $appearances = self::appearances([$locked->id], $actor->tenant_organization_id)->where('gestor_organization_id', $gestorId);

                if ($appearances->isEmpty()) {
                    throw CodedUnprocessable::because(self::NOT_EXTERNAL, 'external_gestor_organization_id', 'La solicitud no tiene residuos descargados por su organización en ese gestor externo.');
                }

                if ($appearances->contains(fn (object $appearance) => ! $appearance->confirmed)) {
                    throw CodedUnprocessable::because(self::NOT_READY, 'service_request', 'La distribución de pesos de ese descargue externo aún no está confirmada.');
                }

                $current = ThirdPartyCertificate::query()
                    ->where('service_request_id', $locked->id)
                    ->where('external_gestor_organization_id', $gestorId)
                    ->where('is_current', true)
                    ->lockForUpdate()
                    ->first();
                $reason = trim((string) ($data['replacement_reason'] ?? ''));

                if ($current !== null && $reason === '') {
                    throw CodedUnprocessable::because(self::REASON_REQUIRED, 'replacement_reason', 'Indique el motivo del reemplazo del certificado del tercero.');
                }

                $stored = StoredFileWriter::store($file, self::FILE_ENTITY_TYPE, $locked->id, self::FILE_CATEGORY, $actor->tenant_organization_id, $actor);

                $current?->forceFill(['is_current' => false])->save();

                $created = ThirdPartyCertificate::query()->create([
                    'tenant_organization_id' => $actor->tenant_organization_id,
                    'service_request_id' => $locked->id,
                    'external_gestor_organization_id' => $gestorId,
                    'generator_organization_id' => $locked->organization_id,
                    'generator_branch_id' => $locked->branch_id,
                    'file_id' => $stored->id,
                    'external_certificate_number' => trim($data['external_certificate_number']),
                    'external_issued_on' => $data['external_issued_on'],
                    'external_gestor_name' => trim($data['external_gestor_name']),
                    'replaces_id' => $current?->id,
                    'replacement_reason' => $current === null ? null : $reason,
                    'uploaded_by' => $actor->id,
                ]);

                SecurityEventLogger::log(
                    $context,
                    $current === null ? 'THIRD_PARTY_CERTIFICATE_UPLOADED' : 'THIRD_PARTY_CERTIFICATE_REPLACED',
                    'SUCCESS',
                    $current === null ? 'Certificado del tercero subido.' : 'Certificado del tercero reemplazado.',
                    $actor,
                    [
                        'third_party_certificate_id' => $created->id,
                        'service_request_id' => $locked->id,
                        'external_gestor_organization_id' => $gestorId,
                        'file_id' => $stored->id,
                        'replaces_id' => $current?->id,
                        'acting_organization_id' => $actor->tenant_organization_id,
                    ],
                );

                return $created;
            });
        } catch (Throwable $exception) {
            if ($stored !== null) {
                try {
                    Storage::disk($stored->storage_provider)->delete($stored->storage_path);
                } catch (Throwable $cleanup) {
                    report($cleanup);
                }
            }

            throw $exception;
        }
    }

    /**
     * Apariciones de ítems de las solicitudes en recepciones EXTERNAL (de la
     * transportadora `$tenantId`, si se da), con su gestor de referencia y si
     * tienen línea en una distribución confirmada no anulada.
     *
     * @param  list<int>  $serviceRequestIds
     * @return Collection<int, object{service_request_id: int, gestor_organization_id: int, tenant_organization_id: int, confirmed: bool}>
     */
    public static function appearances(array $serviceRequestIds, ?int $tenantId = null): Collection
    {
        if ($serviceRequestIds === []) {
            return collect();
        }

        return DB::table('unload_reception_group_items as gi')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->where('r.mode', UnloadReception::MODE_EXTERNAL)
            ->whereNotNull('g.gestor_organization_id')
            ->whereIn('wsri.service_request_id', $serviceRequestIds)
            ->when($tenantId !== null, fn ($query) => $query->where('r.tenant_organization_id', $tenantId))
            ->orderBy('gi.id')
            ->get([
                'wsri.service_request_id', 'g.gestor_organization_id', 'r.tenant_organization_id',
                DB::raw('exists (select 1 from weight_distribution_lines l join weight_distributions d on d.id = l.weight_distribution_id
                    where l.unload_reception_group_item_id = gi.id and d.confirmed_at is not null and d.annulled_at is null) as confirmed'),
            ])
            ->map(function (object $row) {
                $row->service_request_id = (int) $row->service_request_id;
                $row->gestor_organization_id = (int) $row->gestor_organization_id;
                $row->tenant_organization_id = (int) $row->tenant_organization_id;
                $row->confirmed = (bool) $row->confirmed;

                return $row;
            });
    }

    /**
     * Si alguno de los gestores externos de la solicitud está listo para
     * subir por la transportadora `$tenantId` (todas sus apariciones
     * confirmadas).
     *
     * @param  Collection<int, object>  $appearances  de esa solicitud y esa transportadora
     */
    public static function anyReady(Collection $appearances): bool
    {
        return $appearances->groupBy('gestor_organization_id')
            ->contains(fn (Collection $byGestor) => $byGestor->every(fn (object $appearance) => $appearance->confirmed));
    }
}
