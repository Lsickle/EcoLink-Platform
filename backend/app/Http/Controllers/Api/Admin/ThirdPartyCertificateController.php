<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreThirdPartyCertificateRequest;
use App\Http\Resources\ThirdPartyCertificateResource;
use App\Models\File;
use App\Models\ThirdPartyCertificate;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Policies\CertificatePolicy;
use App\Policies\ThirdPartyCertificatePolicy;
use App\Services\Certificates\ThirdPartyCertificateService;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spec 021 (T039; contracts §8; FR-026, FR-027): certificado del tercero.
 *
 * Orden de las respuestas (como `CertificateController`): sin el permiso
 * (`.read` para ver y descargar, `.manage` para subir) → 403; solicitud o
 * certificado no visible, inexistente o uuid mal formado → el mismo 404;
 * parte de la solicitud que no puede subir → 403; después el servicio (422
 * `NOT_EXTERNAL`, `NOT_READY`, `REASON_REQUIRED`).
 */
class ThirdPartyCertificateController extends Controller
{
    /** Contracts §8: versiones visibles, las vigentes primero. */
    public function index(Request $request, string $serviceRequestUuid): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');
        $serviceRequest = $this->serviceRequestFor($serviceRequestUuid, $actor);

        $query = ThirdPartyCertificate::query();
        ThirdPartyCertificatePolicy::applyVisibility($query, $actor, $serviceRequest);

        $certificates = $query->with(ThirdPartyCertificateResource::RELATIONS)
            ->orderByDesc('is_current')->orderByDesc('id')
            ->get();

        return ThirdPartyCertificateResource::collection($certificates)->response($request);
    }

    /** Contracts §8 (FR-026, FR-027): subir o reemplazar → 201. */
    public function store(StoreThirdPartyCertificateRequest $request, string $serviceRequestUuid): JsonResponse
    {
        $actor = $request->user();
        $serviceRequest = $this->serviceRequestFor($serviceRequestUuid, $actor);
        abort_unless(ThirdPartyCertificatePolicy::mayUpload($actor, $serviceRequest), 403, 'No puede subir el certificado del tercero de esta solicitud.');

        $created = ThirdPartyCertificateService::store(
            $serviceRequest,
            $actor,
            [
                'external_gestor_organization_id' => $request->integer('external_gestor_organization_id'),
                'external_certificate_number' => (string) $request->validated('external_certificate_number'),
                'external_issued_on' => (string) $request->validated('external_issued_on'),
                'external_gestor_name' => (string) $request->validated('external_gestor_name'),
                'replacement_reason' => $request->validated('replacement_reason'),
            ],
            $request->file('file'),
            SecurityEventLogger::contextFromRequest($request),
        );

        return (new ThirdPartyCertificateResource($created->load(ThirdPartyCertificateResource::RELATIONS)))->response($request)->setStatusCode(201);
    }

    /** Contracts §8: descarga del PDF como adjunto, registrada en la auditoría. */
    public function file(Request $request, string $certificate): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(CertificatePolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar certificados.');

        $found = Str::isUuid($certificate) ? ThirdPartyCertificate::query()->where('uuid', $certificate)->with('serviceRequest')->first() : null;
        abort_if($found === null || ! ThirdPartyCertificatePolicy::sees($actor, $found), 404, ThirdPartyCertificate::NOT_FOUND_MESSAGE);

        $file = File::query()->findOrFail($found->file_id);

        SecurityEventLogger::log(SecurityEventLogger::contextFromRequest($request), 'THIRD_PARTY_CERTIFICATE_DOWNLOADED', 'SUCCESS', 'Certificado del tercero descargado.', $actor, [
            'third_party_certificate_id' => $found->id,
            'service_request_id' => $found->service_request_id,
            'file_id' => $file->id,
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);

        return Storage::disk($file->storage_provider)->download($file->storage_path, $file->downloadFilename(), [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** El mismo 404 si el uuid está mal formado, no existe o el actor no es parte. */
    private function serviceRequestFor(string $uuid, User $actor): WasteServiceRequest
    {
        $found = Str::isUuid($uuid) ? WasteServiceRequest::query()->where('uuid', $uuid)->first() : null;
        abort_if($found === null || ! ThirdPartyCertificatePolicy::isPartyOf($actor, $found), 404, ThirdPartyCertificatePolicy::NOT_FOUND_MESSAGE);

        return $found;
    }
}
